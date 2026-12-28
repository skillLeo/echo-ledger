<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\CompletionMode;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeFinalJob;
use App\Models\Transcript;
use App\Services\Accuracy\EngineRuns;
use App\Services\EngineWait;
use App\Services\Health\ErrorAlerts;
use App\Services\ProviderCopyEraser;
use App\Services\TempFileSweeper;
use App\Services\TranscriptStore;
use App\Stt\EngineLimits;
use App\Stt\Exceptions\ProviderJobFailed;
use App\Stt\Exceptions\ProviderNotConfigured;
use App\Stt\SttManager;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Safety net for missed webhooks (PLAN.md D11): polls stuck async jobs, re-queues lost submissions,
 * retries provider-side deletes, and fails jobs that never finish or whose result cannot be read.
 */
final class ReconcileTranscripts extends Command
{
    /** Answers to a read that stay the same however often it is asked: the key is refused, its account is empty, or it knows no such job (it was replaced by another account's). */
    private const REFUSED = [400, 401, 402, 403, 404, 410];

    protected $signature = 'stt:reconcile {--limit=50}';

    protected $description = 'Poll providers for transcripts whose webhook never arrived';

    public function handle(SttManager $stt, TranscriptStore $store, ProviderCopyEraser $copies): int
    {
        $limit = (int) $this->option('limit');

        // 1. Submitted async jobs with no webhook after 10 minutes.
        Transcript::query()
            ->whereIn('status', [TranscriptStatus::Submitted->value, TranscriptStatus::Processing->value])
            ->whereNotNull('provider_job_id')
            ->where('submitted_at', '<', now()->subMinutes(10))
            ->orderBy('submitted_at')->limit($limit)->get()
            ->each(function (Transcript $transcript) use ($stt, $store, $copies): void {
                $provider = SttProviderKey::tryFrom($transcript->provider);
                if ($provider === null) {
                    return;
                }
                $driver = $stt->driver($provider);
                if ($driver->capabilities()->mode !== CompletionMode::AsyncWebhook) {
                    return;
                }
                try {
                    $result = $driver->fetchResult($transcript);
                    if ($result !== null) {
                        $store->complete($transcript, $result);
                        $this->info("Recovered transcript {$transcript->id}");
                    } elseif (self::overdue($transcript)) {
                        // It hangs: the next engine is asked at once, whatever an Urdu or Auto recording may wait for this one.
                        $store->fail($transcript, TranscriptErrorCode::ProviderTimeout->message(), TranscriptErrorCode::ProviderTimeout, mayWait: false);
                    } else {
                        return; // still working on it
                    }
                } catch (ProviderJobFailed $e) {
                    $store->fail($transcript, TranscriptErrorCode::rejectedMessage($e->getMessage()), TranscriptErrorCode::ProviderRejected);
                } catch (Throwable $e) {
                    $failed = self::failUnread($transcript, $e, $store);
                    // After the recording went on: a mail takes as long as the mail server does. Not $e itself: its message can
                    // repeat what the company answered.
                    ErrorAlerts::companyRefused($provider->value, 'result', $e, "A result at {$provider->value} could not be read: ".ProviderCopyEraser::reason($e));
                    if (! $failed) {
                        return; // asked again on the next run
                    }
                }
                // Pending again (it waits for this engine, EngineWait, or is re-run in another language): its copy is
                // already queued for deletion.
                if ($transcript->status !== TranscriptStatus::Pending) {
                    $copies->eraseAndMark($transcript);
                }
            });

        // 2. Pending transcripts whose job was lost (e.g. queue table cleared). One that waits for its engine (EngineWait)
        //    has its run queued for later: it is queued again only when that run is well overdue.
        Transcript::query()
            ->where('status', TranscriptStatus::Pending->value)
            ->whereNull('provider_job_id')
            ->where('updated_at', '<', now()->subMinutes(30))
            ->limit($limit)->get()
            ->filter(fn (Transcript $t): bool => EngineWait::due($t))
            ->each(fn (Transcript $t) => TranscribeFinalJob::dispatch($t->id));

        // 3. Provider copies whose delete failed earlier and is due again, then those of finished transcripts that nobody
        //    asked to delete yet, at every company that keeps one (SttProvider::keepsCopy).
        try {
            $copies->retryDue($limit);
            $copies->eraseForgotten($limit);
        } catch (Throwable $e) {
            report($e);
        }

        // 4. Submits that never returned (the worker or request died mid-call): a provider job may exist and be billed,
        //    so it is not resubmitted automatically; the admin retries from the console.
        Transcript::query()
            ->where('status', TranscriptStatus::Processing->value)
            ->whereNull('provider_job_id')
            ->where('updated_at', '<', now()->subMinutes(30))
            ->limit($limit)->get()
            ->each(fn (Transcript $t) => $store->failWith($t, TranscriptErrorCode::Interrupted));

        // 5. Callbacks that came before our start was answered: once another engine has the recording, the copy goes.
        try {
            $copies->settleEarlyCallbacks($limit);
        } catch (Throwable $e) {
            report($e);
        }

        // 6. Comparison runs that wait for a version of their engine which has ended or is gone.
        try {
            app(EngineRuns::class)->startWaiting($limit);
        } catch (Throwable $e) {
            report($e);
        }

        // Last: plaintext audio and upload parts left behind by crashed requests or workers.
        try {
            app(TempFileSweeper::class)->sweep();
        } catch (Throwable $e) {
            report($e);
        }

        return self::SUCCESS;
    }

    /** No usable result after the time that a recording of this length may take (EngineLimits): its job has failed. */
    private static function overdue(Transcript $transcript): bool
    {
        return $transcript->submitted_at?->lt(now()->subMinutes(EngineLimits::finishMinutes(EngineLimits::soundMs($transcript->captureSession)))) === true;
    }

    /**
     * A finished job whose result could not be read: the engine has failed when its answer will not change (REFUSED, or
     * its key is gone) and when it is overdue. Then the next engine takes over and the person can try again, as after any
     * failure. False when there is nothing more to do now: most often it is asked again on the next run.
     */
    private static function failUnread(Transcript $transcript, Throwable $e, TranscriptStore $store): bool
    {
        // As it is stored: the error may have come after its result was stored, or it was deleted meanwhile.
        $stored = $transcript->fresh();
        if ($stored === null || ! in_array($stored->status, [TranscriptStatus::Submitted, TranscriptStatus::Processing], true)) {
            return false;
        }
        $transcript->setRawAttributes($stored->getAttributes(), true);
        $status = $e instanceof RequestException ? $e->response->status() : null;
        if ($e instanceof ProviderNotConfigured) {
            $store->fail($transcript, $e->getMessage(), TranscriptErrorCode::ProviderNotConfigured);
        } elseif (in_array($status, self::REFUSED, true)) {
            $store->fail($transcript, TranscriptErrorCode::rejectedMessage("its result could not be read (HTTP {$status})"), TranscriptErrorCode::ProviderRejected, $e->response);
        } elseif (self::overdue($transcript)) {
            // An Urdu or Auto recording has waited for this engine since it was sent, not from now on.
            EngineWait::began($transcript, $transcript->submitted_at ?? now());
            $store->failWith($transcript, TranscriptErrorCode::ProviderTimeout);
        } else {
            return false;
        }

        return true;
    }
}

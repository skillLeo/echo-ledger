<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptStatus;
use App\Models\Transcript;
use App\Models\WebhookEvent;
use App\Services\Accuracy\EngineRuns;
use App\Services\ProviderCopyEraser;
use App\Services\TranscriptStore;
use App\Stt\Data\WebhookJob;
use App\Stt\Exceptions\ProviderJobFailed;
use App\Stt\SttManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Fetches the finished transcript for a verified webhook, stores it in one transaction, THEN deletes the
 * provider-side copy (transcript + uploaded audio) and records provider_deleted_at. The copy of a job that no recording
 * waits for is only queued for deletion.
 */
final class ProcessSttWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 300;

    /** @var list<int> */
    public array $backoff = [30, 60, 120, 300];

    public function __construct(public readonly int $webhookEventId) {}

    public function handle(SttManager $stt, TranscriptStore $store, ProviderCopyEraser $copies): void
    {
        $event = WebhookEvent::query()->find($this->webhookEventId);
        // A callback nobody waits for is not read; what its company keeps of the job is queued for deletion.
        if ($event === null || $event->processed_at !== null || $copies->settle($event) || $event->transcript === null) {
            return;
        }
        $transcript = $event->transcript;
        $this->nameJob($event, $transcript);

        $driver = $stt->driver(SttProviderKey::from($event->provider));
        try {
            $result = $driver->fetchResult($transcript, $event->payload);
        } catch (ProviderJobFailed $e) {
            $store->fail($transcript, TranscriptErrorCode::rejectedMessage($e->getMessage()), TranscriptErrorCode::ProviderRejected);
            $this->deleteRemoteQuietly($event);
            $event->update(['status' => 'processed', 'processed_at' => now(), 'payload' => null]);
            app(EngineRuns::class)->afterRun($transcript->id);

            return;
        }

        if ($result === null) {
            // Provider not finished yet. Under inline (sync) execution release() would re-run immediately, so hand
            // the retry to the real queue instead.
            if ($this->job !== null && $this->job->getConnectionName() === 'sync') {
                self::dispatch($this->webhookEventId)->delay(now()->addSeconds(60));
            } else {
                $this->release(60);
            }

            return;
        }

        $store->complete($transcript, $result);
        $this->deleteRemoteQuietly($event);
        // Drop the (encrypted) raw payload once normalized data is stored.
        $event->update(['status' => 'processed', 'processed_at' => now(), 'payload' => null]);
        app(EngineRuns::class)->afterRun($transcript->id);
    }

    /**
     * ElevenLabs can call back before our start is answered, or answer it without the job's id: the callback, which holds
     * the whole result, names it. Without it the copy could not be asked for.
     */
    private function nameJob(WebhookEvent $event, Transcript $transcript): void
    {
        $job = $event->provider === SttProviderKey::ElevenLabs->value ? WebhookJob::named(SttProviderKey::ElevenLabs, $event->payload) : null;
        if ($job?->id !== null && ($transcript->provider_job_id ?? '') === '') {
            $transcript->update(['provider_job_id' => $job->id]);
        }
    }

    private function deleteRemoteQuietly(WebhookEvent $event): void
    {
        $transcript = $event->transcript;
        // Pending again when it waits for this engine (EngineWait) or is re-run in another language: this job's copy is
        // already queued for deletion, and the transcript has no copy of its own to mark deleted.
        if ($transcript === null || $transcript->status === TranscriptStatus::Pending) {
            return;
        }
        $eraser = app(ProviderCopyEraser::class);
        if (($event->payload['type'] ?? null) === 'webhook_error' && ($transcript->provider_transcript_id ?? '') === '') {
            $eraser->nothingKept($transcript);

            return;
        }
        $eraser->eraseAndMark($transcript); // A failed delete is queued for stt:reconcile.
    }

    public function failed(?Throwable $exception): void
    {
        WebhookEvent::query()->whereKey($this->webhookEventId)->update([
            'status' => 'failed',
            'error' => mb_substr($exception?->getMessage() ?? 'Webhook processing failed.', 0, 2000),
        ]);
    }
}

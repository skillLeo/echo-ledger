<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\SttProviderKey;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessSttWebhookJob;
use App\Models\Transcript;
use App\Models\WebhookEvent;
use App\Services\ProviderCopyEraser;
use App\Stt\Data\WebhookJob;
use App\Stt\Exceptions\InvalidWebhookSignature;
use App\Stt\SttManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Throwable;

/**
 * POST /api/webhooks/stt/{provider} — public. Verify → record idempotently → respond fast → process in a job.
 * 401 on bad signatures (final, not retried); 5xx only for transient faults so the provider retries.
 */
final class SttWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, SttManager $stt, ProviderCopyEraser $copies): JsonResponse
    {
        $key = SttProviderKey::tryFrom($provider);
        if (! in_array($key, WebhookJob::COMPANIES, true)) {
            return response()->json(['message' => 'Not found.', 'code' => 'not_found'], 404);
        }

        try {
            $envelope = $stt->driver($key)->verifyWebhook($request);
        } catch (InvalidWebhookSignature $e) {
            logger()->warning('Rejected STT webhook', ['provider' => $provider, 'reason' => $e->getMessage(), 'ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature.', 'code' => 'invalid_signature'], 401);
        }

        // A recording in the undo bin (B17) takes no provider results: its provider copy was erased on delete.
        $transcript = $envelope->transcriptRef
            ? Transcript::query()->whereHas('captureSession', fn ($q) => $q->whereNull('deleted_at'))->find($envelope->transcriptRef)
            : null;
        $unknown = $transcript === null || $transcript->provider !== $key->value;
        $mismatch = ! $unknown && $envelope->jobId !== null && ($transcript->provider_job_id ?? '') !== '' && $transcript->provider_job_id !== $envelope->jobId;

        try {
            // A job nobody waits for: another engine has the recording, or it is gone. The company took it all the same
            // (its answer to our start may have been lost) and keeps a copy, which is queued for deletion. An id that is
            // not one of ours means a job that another system started at ElevenLabs with the same webhook.
            if (($unknown || $mismatch) && Str::isUlid((string) $envelope->transcriptRef)) {
                $copies->eraseStray($key, WebhookJob::named($key, $envelope->payload), $envelope->transcriptRef);
            }
            if ($unknown) {
                return response()->json(['received' => true, 'ignored' => 'unknown transcript']); // 2xx: never retry
            }
            if ($mismatch) {
                return response()->json(['message' => 'Job id mismatch.', 'code' => 'conflict'], 409);
            }
            $event = WebhookEvent::query()->createOrFirst(
                ['provider' => $key->value, 'idempotency_key' => $envelope->idempotencyKey],
                ['transcript_id' => $transcript->id, 'payload' => $envelope->payload, 'status' => 'received'],
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Temporary failure.', 'code' => 'service_unavailable'], 503);
        }

        if ($event->wasRecentlyCreated) {
            // Process inline: the provider only calls back once the result is ready, so the device sees the final
            // transcript in seconds instead of waiting up to a minute for the next scheduled queue run. A transient
            // provider error falls back to the queue, which cron drains and stt:reconcile backstops.
            try {
                Bus::dispatchNow(new ProcessSttWebhookJob($event->id));
            } catch (Throwable $e) {
                report($e);
                ProcessSttWebhookJob::dispatch($event->id);
            }
        }

        return response()->json(['received' => true]);
    }
}

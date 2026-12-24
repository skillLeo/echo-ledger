<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessFreemiusWebhookJob;
use App\Models\WebhookEvent;
use App\Services\CardPayments\CardPaymentEvents;
use App\Services\CardPayments\Freemius;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * POST /api/webhooks/freemius: public (no session, no CSRF), throttled. Card payments' events, in this order:
 * - Freemius not set up (API Credentials): 503.
 * - No `x-signature`, or not the secret key's HMAC-SHA256 of the raw body: 401, nothing stored or applied.
 * - Signed, but for another product (`plugin_id`, when present): 403.
 * - Without a readable `created` time: 200, nothing stored or applied (it could not be put in order with the others).
 * - Older than the window webhook_events are kept for (the retention days; 7 without one): 200, nothing applied, one
 *   line in the log without the event, since a replay that old could no longer be recognised.
 * - Stored once in webhook_events under its `id` (or the raw body's SHA-256 without one): a key already stored is a
 *   replay, 200 and nothing done. Otherwise it is applied at once (ProcessFreemiusWebhookJob; on the queue if that
 *   fails) and answered 200.
 */
final class FreemiusWebhookController extends Controller
{
    public const PROVIDER = 'freemius';

    /** A Freemius event is a few kilobytes; anything far bigger is not one. */
    public const MAX_BYTES = 524288;

    /** The replay window when webhook_events have none. */
    public const FALLBACK_WINDOW_DAYS = 7;

    public function __invoke(Request $request, Freemius $freemius): JsonResponse
    {
        if (! $freemius->configured()) {
            return response()->json(['message' => 'Card payments are not set up.', 'code' => 'not_configured'], 503);
        }
        $body = $request->getContent();
        if (strlen($body) > self::MAX_BYTES) {
            return response()->json(['message' => 'Too large.', 'code' => 'too_large'], 413);
        }
        // The raw body as received, before anything reads it as JSON.
        if (! $freemius->signs($body, $request->header('x-signature'))) {
            logger()->warning('Rejected Freemius webhook', ['reason' => $request->hasHeader('x-signature') ? 'wrong signature' : 'no signature', 'ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature.', 'code' => 'invalid_signature'], 401);
        }
        $event = json_decode($body, true);
        if (! is_array($event)) {
            return response()->json(['message' => 'Not an event.', 'code' => 'invalid_event'], 400);
        }
        $product = $event['plugin_id'] ?? null;
        if ($product !== null && $product !== '' && Freemius::id($product) !== $freemius->productId()) {
            logger()->warning('Rejected Freemius webhook', ['reason' => 'another product', 'ip' => $request->ip()]);

            return response()->json(['message' => 'Not this product.', 'code' => 'wrong_product'], 403);
        }
        $created = CardPaymentEvents::createdAt($event);
        if ($created === null) {
            logger()->info('Ignored a Freemius event without its time', ['type' => is_string($event['type'] ?? null) ? mb_substr($event['type'], 0, 64) : null]);

            return response()->json(['received' => true, 'ignored' => 'no time']);
        }
        $window = WebhookEvent::keepDays() > 0 ? WebhookEvent::keepDays() : self::FALLBACK_WINDOW_DAYS;
        if ($created->lessThan(now()->subDays($window))) {
            logger()->info('Ignored a Freemius event older than the replay window', ['type' => is_string($event['type'] ?? null) ? mb_substr($event['type'], 0, 64) : null, 'window_days' => $window]);

            return response()->json(['received' => true, 'ignored' => 'too old']);
        }
        $id = $event['id'] ?? null;
        $key = (is_string($id) || is_int($id)) && trim((string) $id) !== '' ? mb_substr(trim((string) $id), 0, 191) : hash('sha256', $body);

        try {
            $stored = WebhookEvent::query()->createOrFirst(['provider' => self::PROVIDER, 'idempotency_key' => $key], ['payload' => $event, 'status' => 'received']);
        } catch (Throwable $e) {
            // The kind of failure only: a database error's message can hold what the event held.
            logger()->error('Could not store a Freemius event', ['error' => class_basename($e)]);

            return response()->json(['message' => 'Temporary failure.', 'code' => 'service_unavailable'], 503);
        }
        if (! $stored->wasRecentlyCreated) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }
        try {
            Bus::dispatchNow(new ProcessFreemiusWebhookJob($stored->id));
        } catch (Throwable $e) {
            logger()->warning('Card payment event failed; queued to try again', ['webhook_event' => $stored->id, 'error' => class_basename($e)]);
            ProcessFreemiusWebhookJob::dispatch($stored->id);
        }

        return response()->json(['received' => true]);
    }
}

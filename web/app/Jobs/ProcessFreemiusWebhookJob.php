<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\WebhookEvent;
use App\Services\CardPayments\CardPaymentEvents;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Applies a verified, stored Freemius event (CardPaymentEvents) once: run at once by the webhook, and on the queue
 * when that failed, as ProcessSttWebhookJob is. The (encrypted) event is dropped once applied; the row stays as the
 * event's mark until it is pruned, so a replay finds it.
 */
final class ProcessFreemiusWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 120;

    /** @var list<int> */
    public array $backoff = [30, 60, 120, 300];

    public function __construct(public readonly int $webhookEventId) {}

    public function handle(CardPaymentEvents $events): void
    {
        $event = WebhookEvent::query()->find($this->webhookEventId);
        if ($event === null || $event->processed_at !== null || $event->provider !== 'freemius') {
            return;
        }
        $outcome = $events->handle(is_array($event->payload) ? $event->payload : []);
        $event->forceFill(['status' => 'processed', 'processed_at' => now(), 'payload' => null, 'error' => null])->save();
        // What it did, never what it held.
        logger()->info('Card payment event processed', ['webhook_event' => $event->id, 'outcome' => $outcome]);
    }

    public function failed(?Throwable $exception): void
    {
        // The reason only: the event (a customer's email among it) stays encrypted in its row, and out of the log.
        WebhookEvent::query()->whereKey($this->webhookEventId)->update([
            'status' => 'failed',
            'error' => mb_substr($exception !== null ? class_basename($exception).': '.$exception->getMessage() : 'Card payment event failed.', 0, 2000),
        ]);
    }
}

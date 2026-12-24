<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Filament\Admin\Pages\UpgradeRequestsPage;
use App\Models\WebhookEvent;
use App\Services\CardPayments\CardPaymentEvents;
use App\Services\Entitlements\UpgradeRequests;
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
        // The kind of failure only: the event (a customer's email among it) stays encrypted in its row, and out of the
        // log; a database error's message could hold it.
        WebhookEvent::query()->whereKey($this->webhookEventId)->update([
            'status' => 'failed',
            'error' => $exception !== null ? class_basename($exception) : 'Card payment event failed.',
        ]);
        logger()->error('Card payment event failed for good', ['webhook_event' => $this->webhookEventId, 'error' => $exception !== null ? class_basename($exception) : null]);
        // A payment nobody applied: the staff who answer upgrade requests hear of it (bell and email).
        try {
            app(UpgradeRequests::class)->alertStaffAbout('Card payment event failed',
                "A Freemius event (webhook event {$this->webhookEventId}) could not be applied after {$this->tries} tries, so nothing it says was changed here. "
                .'Check the customer\'s plan against Freemius, and the server log for that webhook event.',
                null, UpgradeRequestsPage::getUrl(panel: 'admin'), 'Open upgrade requests');
        } catch (Throwable $e) {
            logger()->error('Could not tell staff of a failed card payment event', ['webhook_event' => $this->webhookEventId, 'error' => class_basename($e)]);
        }
    }
}

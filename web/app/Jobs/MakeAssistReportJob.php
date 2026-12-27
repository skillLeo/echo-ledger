<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AssistSession;
use App\Models\Scopes\WorkspaceScope;
use App\Services\Assist\AssistReport;
use App\Services\Usage\AiRest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The report of an ended Live Assist session (GET /api/assist/sessions/{id}/report, v1.9 L7: App\Services\Assist\
 * AssistReport). It runs about 30 seconds after the end, so the relay's last posts are in; one that arrives later
 * anyway marks the report stale and it is made again (stale()).
 */
final class MakeAssistReportJob implements ShouldQueue
{
    use Queueable;

    /** Once: a retry would bill the model again (a report made again is counted in its runs instead). */
    public int $tries = 1;

    /** Longer than one model request (ClaudeAssistReportAi::TIMEOUT_SECONDS), so the worker never cuts one off. */
    public int $timeout = 420;

    /** The queue (and its connection) of its own: config/queue.php `assist-reports`, retry_after 480 s. */
    public const QUEUE = 'assist-reports';

    /** A report without the AI's part, because the AI answers nothing for now (AiRest): asked for again this often, */
    private const LATER_MINUTES = 60;

    /** and no longer once the call is this old. */
    private const LATER_DAYS = 14;

    public function __construct(public readonly string $sessionId)
    {
        $this->onConnection(self::QUEUE)->onQueue(self::QUEUE);
    }

    /** Queues the report of [$session], after the wait for the relay's last posts. */
    public static function enqueue(AssistSession $session): void
    {
        self::dispatch($session->id)->delay(now()->addSeconds((int) config('assist.report_delay_seconds', 30)));
    }

    /**
     * The relay posted to an ended session (a suggestion's words, the facts or the summary): its report is made again
     * with it. A report already queued reads it when it runs; one being made sees the count change and runs again.
     */
    public static function stale(AssistSession $session): void
    {
        if (! $session->ended()) {
            return;
        }
        $requeue = DB::transaction(function () use ($session): bool {
            $locked = AssistSession::query()->withoutGlobalScope(WorkspaceScope::class)->withTrashed()->lockForUpdate()->find($session->id);
            if (! $locked instanceof AssistSession || $locked->trashed()) {
                return false;
            }
            $ready = $locked->report_status === 'ready';
            $locked->forceFill(['report_rev' => $locked->report_rev + 1, 'report_status' => 'queued'])->save();

            return $ready;
        });
        if ($requeue) {
            self::enqueue($session);
        }
    }

    /** The job failed (an error, its timeout, or a worker that died and the queue gave it back): once more, then failed. */
    public function failed(?\Throwable $e = null): void
    {
        $session = AssistSession::query()->withoutGlobalScope(WorkspaceScope::class)->find($this->sessionId);
        if ($session instanceof AssistSession) {
            self::retryOrFail($session);
        }
    }

    /**
     * A report that did not come: queued once more (report_requeued_at), and after that marked failed ("report":
     * "failed" on the session; the console says so). One already made stays.
     */
    public static function retryOrFail(AssistSession $session): void
    {
        if ($session->report_status === 'ready') {
            return;
        }
        // A report made again (a late post from the relay) that did not come: the one made before stays, ready.
        if ($session->report !== null) {
            $session->forceFill(['report_status' => 'ready', 'report_requeued_at' => null])->save();

            return;
        }
        if ($session->report_requeued_at === null) {
            $session->forceFill(['report_requeued_at' => now(), 'report_status' => 'queued'])->save();
            self::enqueue($session);

            return;
        }
        $session->forceFill(['report_status' => 'failed'])->save();
    }

    public function handle(): void
    {
        $session = AssistSession::query()->withoutGlobalScope(WorkspaceScope::class)->find($this->sessionId);
        // Only one that is asked for: End sent twice queues two jobs, and the second finds the report made. One still
        // without the AI's part is asked for by later().
        if (! $session instanceof AssistSession || ! $session->ended() || ($session->report_status !== 'queued' && ! self::waitsForAi($session))) {
            return;
        }
        if ($session->report_status !== 'queued' && AiRest::on()) {
            self::later($session);

            return;
        }
        $rev = $session->report_rev;
        $report = app(AssistReport::class)->make($session, $session->report);
        $again = DB::transaction(function () use ($session, $rev, $report): bool {
            $locked = AssistSession::query()->withoutGlobalScope(WorkspaceScope::class)->lockForUpdate()->find($session->id);
            if (! $locked instanceof AssistSession) {
                return false;
            }
            // The relay posted while this report was being made: keep it for now and make it again.
            $changed = $locked->report_rev !== $rev;
            // Ready: a requeue before it no longer counts (a later failure may be queued once more).
            $locked->forceFill(['report' => $report, 'report_status' => $changed ? 'queued' : 'ready', 'report_requeued_at' => $changed ? $locked->report_requeued_at : null])->save();

            return $changed;
        });
        if ($again) {
            self::enqueue($session);
        } elseif (self::waitsForAi($session->refresh())) {
            self::later($session);
        }
    }

    /** Whether [$session]'s report is there without the AI's part, only because the AI answered nothing (AiRest). */
    private static function waitsForAi(AssistSession $session): bool
    {
        return $session->report_status === 'ready' && ($session->report['ai']['reason'] ?? null) === AiRest::REASON;
    }

    /** Nobody can ask for a report again by hand, so it asks by itself, one job at a time for a session. */
    private static function later(AssistSession $session): void
    {
        if ($session->ended_at?->lt(now()->subDays(self::LATER_DAYS)) || ! Cache::add('assist.report.later.'.$session->id, true, now()->addMinutes(self::LATER_MINUTES - 1))) {
            return;
        }
        self::dispatch($session->id)->delay(now()->addMinutes(self::LATER_MINUTES));
    }
}

<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\Scopes\WorkspaceScope;
use App\Services\Assist\AssistBudget;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistReport;
use App\Services\Usage\AiRest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The report of an ended Live Assist session (GET /api/assist/sessions/{id}/report, v1.9 L7: App\Services\Assist\
 * AssistReport). It runs about 30 seconds after the end, so the relay's last posts are in; one that arrives later
 * anyway marks the report stale and it is made again (stale()).
 *
 * A report whose AI part has to wait (AssistReport::WAITS) stays ready without it and is asked for again: each hour while
 * the AI answers nothing, and when the person's other call is over (wake()), with a look every 15 minutes in case its app
 * never says so. What does not come by itself a person may ask for again (again()).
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

    /** A report that waits for the AI's part is asked for again after so many minutes: while the AI answers nothing for now, */
    private const LATER_MINUTES = 60;

    /** while another call of the person holds the money (wake() is sooner when that one ends), */
    private const HELD_MINUTES = 15;

    /** and when that call is over already. */
    private const SOON_MINUTES = 1;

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
    public function failed(?Throwable $e = null): void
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
        // A report made again (a late post from the relay) that did not come: the one made before stays, ready.
        if ($session->report_status !== 'ready' && $session->report !== null) {
            $session->forceFill(['report_status' => 'ready', 'report_requeued_at' => null])->save();
        }
        if ($session->report_status === 'ready') {
            // One that waits for the AI's part goes on waiting.
            if (self::waits($session)) {
                self::later($session);
            }

            return;
        }
        if ($session->report_requeued_at === null) {
            $session->forceFill(['report_requeued_at' => now(), 'report_status' => 'queued'])->save();
            self::enqueue($session);

            return;
        }
        $session->forceFill(['report_status' => 'failed'])->save();
    }

    /**
     * A call of the person is over, and the money its token held is free: their reports that waited for it are asked for now,
     * the oldest first. The next call may begin before the worker looks: it leaves them their money (waitingCents()).
     */
    public static function wake(AssistSession $over): void
    {
        try {
            foreach (self::unpaid($over->user_id, $over->practice)->get() as $session) {
                if (self::waits($session) && $session->report['ai']['reason'] === AssistBudget::HELD) {
                    self::dispatch($session->id);
                }
            }
        } catch (Throwable $e) {
            report($e); // the end of a call never fails because of a report: the next look finds it
        }
    }

    /**
     * What the reports of [$session]'s person that wait for a call to be over may cost at most, in US cents, the oldest
     * first: [$session] begins now, and leaves them room (RelayToken::claims()). Nothing of their calls is read for it.
     *
     * @return list<int>
     */
    public static function waitingCents(AssistSession $session): array
    {
        try {
            $ids = self::unpaid($session->user_id, $session->practice)->pluck('id')->all();

            // Some caches give a number back as text.
            return array_values(array_map(intval(...), array_filter(Cache::many(array_map(AssistReport::needs(...), $ids)), is_numeric(...))));
        } catch (Throwable $e) {
            report($e); // the start of a call never fails because of a report: it waits on

            return [];
        }
    }

    /** Whether the AI's part of [$session]'s report is missing and comes by itself. */
    public static function waits(AssistSession $session): bool
    {
        return self::forNow($session) && ! AssistReport::tooOld($session);
    }

    /**
     * Whether a person may ask for [$session]'s report again (again()): it could not be made, or the AI's part is missing and
     * does not come by itself. Not when nothing was said, not when there was too much for one answer (`cut`: it would be paid
     * again and end the same), and not after the last of `assist.report.max_runs`.
     */
    public static function canAskAgain(AssistSession $session): bool
    {
        $ai = (array) ($session->report['ai'] ?? []);

        return $session->ended() && match ($session->report_status) {
            'failed' => true,
            'ready' => AssistReport::lacksAi($session) && ($ai['reason'] ?? null) !== 'nothing_said' && ! ($ai['cut'] ?? false) && ! self::waits($session)
                && (int) ($ai['runs'] ?? 0) < (int) config('assist.report.max_runs', 3),
            default => false,
        };
    }

    /**
     * A person asks for the report again (canAskAgain()): it is made at once.
     *
     * @throws ApiError what is in the way now
     */
    public static function again(AssistSession $session): void
    {
        // One that could not be made at all comes also without the AI's part.
        if ($session->report !== null) {
            app(AssistReport::class)->assertCanBeWritten($session);
        }
        $asked = DB::transaction(function () use ($session): bool {
            $locked = AssistSession::query()->withoutGlobalScope(WorkspaceScope::class)->lockForUpdate()->find($session->id);
            if (! $locked instanceof AssistSession || ! self::canAskAgain($locked)) {
                return false;
            }
            $locked->forceFill(['report_status' => 'queued', 'report_requeued_at' => null])->save();

            return true;
        });
        if ($asked) {
            self::dispatch($session->id);
        }
    }

    public function handle(): void
    {
        // One job at a time makes a session's report: the end of another call, the next look and a person may ask for it at
        // the same moment, and it is paid once. Whoever comes second leaves it to the first.
        $turn = Cache::lock('assist.report.making.'.$this->sessionId, $this->timeout + 30);
        if (! $turn->get()) {
            return;
        }
        try {
            $next = $this->make();
        } finally {
            $turn->release();
        }
        if ($next !== null) {
            $next();
        }
    }

    /** @return (\Closure(): void)|null what is asked for after it */
    private function make(): ?\Closure
    {
        $session = AssistSession::query()->withoutGlobalScope(WorkspaceScope::class)->find($this->sessionId);
        // Only one that is asked for: End sent twice queues two jobs, and the second finds the report made. One still
        // without the AI's part is asked for by later() and wake().
        if (! $session instanceof AssistSession || ! $session->ended() || ($session->report_status !== 'queued' && ! self::forNow($session))) {
            return null;
        }
        // Still the same in the way: the rest of the report is there already, and is not made again for nothing (but when the
        // cache was emptied, so that it is known again what it needs).
        $reason = $session->report['ai']['reason'] ?? null;
        if ($session->report_status !== 'queued' && self::waits($session) && self::inTheWay($session) === $reason
            && ($reason !== AssistBudget::HELD || Cache::has(AssistReport::needs($session->id)))) {
            return fn () => self::later($session);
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
            return fn () => self::enqueue($session);
        }

        return self::waits($session->refresh()) ? fn () => self::later($session) : null;
    }

    /** Whether [$session]'s report is there without the AI's part, for a reason that passes (AssistReport::WAITS). */
    private static function forNow(AssistSession $session): bool
    {
        return $session->report_status === 'ready' && in_array($session->report['ai']['reason'] ?? null, AssistReport::WAITS, true);
    }

    /** Which of AssistReport::WAITS surely still keeps the AI's part of [$session]'s report back; null: only asking tells. */
    private static function inTheWay(AssistSession $session): ?string
    {
        if (AiRest::on()) {
            return AiRest::REASON;
        }
        $plans = app(AssistPlans::class);

        return $plans->onNow($session->user_id) !== null && $plans->left($session->workspace_id, $session->user_id, $session->practice)['cents_left'] < 1 ? AssistBudget::HELD : null;
    }

    /** A report that waits asks for itself again, one job at a time for a session. */
    private static function later(AssistSession $session): void
    {
        $minutes = match (true) {
            ($session->report['ai']['reason'] ?? null) === AiRest::REASON => self::LATER_MINUTES,
            app(AssistPlans::class)->onNow($session->user_id) !== null => self::HELD_MINUTES,
            default => self::SOON_MINUTES,
        };
        if (Cache::add('assist.report.later.'.$session->id, true, now()->addSeconds($minutes * 60 - 30))) {
            self::dispatch($session->id)->delay(now()->addMinutes($minutes));
        }
    }

    /**
     * The person's calls, or practices, of the last two weeks whose report is there and whose AI part was never paid, the
     * oldest first. Those that wait are among them; the reports of the others (encrypted) need not be read.
     *
     * @return EloquentBuilder<AssistSession>
     */
    private static function unpaid(int $userId, bool $practice): EloquentBuilder
    {
        return AssistSession::query()->withoutGlobalScope(WorkspaceScope::class)->where('user_id', $userId)->where('practice', $practice)
            ->where('started_at', '>', now()->subDays(AssistReport::WAIT_DAYS + 1))->where('report_status', 'ready')
            ->whereNotExists(fn (Builder $q) => $q->from('assist_usage')->whereColumn('assist_usage.assist_session_id', 'assist_sessions.id')
                ->where('assist_usage.kind', 'report')->where('assist_usage.outcome', 'done'))
            ->orderBy('started_at');
    }
}

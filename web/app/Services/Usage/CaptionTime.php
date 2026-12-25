<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Models\CaptureSession;
use App\Models\SttGrant;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The live captions' time, checked against the lines they wrote (docs/API.md "Caption time"). An app says itself how
 * long its captions streamed (`POST /api/usage`); the recording's live transcript shows for which part of the
 * recording there were lines, and a line means its stream was open. When an app reported clearly less than that, the
 * server counts the difference in one usage row of its own, `captions/{recording id}`.
 *
 * - The lines are the least that was streamed: captions turned on late, or off in the middle, are not counted for the
 *   time without lines. Only a pause of JOINED_GAP_MS or less between two lines counts as streamed.
 * - Only what the server gave is counted: with no captions grant of an engine it pays for given to this device during
 *   the recording, nothing is (an engine on the device, another person's key). Never more than those grants could
 *   stream, nor than the recording's own length, on each channel.
 * - Every report and every charge of a grant (SttGrants::chargeExpired) lowers the row by what it counts, however late
 *   it comes, so nothing is counted twice. When nothing is missing any more the row goes.
 */
final class CaptionTime
{
    /** What the row names as its model (Admin › Usage). */
    public const MODEL = 'captions not reported';

    /** Between two lines, a silence this long at most counts as streamed: nobody turns captions off and on in it. */
    public const JOINED_GAP_MS = 60_000;

    /**
     * An honest report may be this much shorter than its lines, on each channel, for each grant: what was said while the
     * stream connected is sent at once when it opens, and the pause between two streams counts as joined.
     */
    public const SLACK_MS = 60_000;

    /** With many streams the slack is at most this share of the lines' time. */
    public const SLACK_SHARE = 0.25;

    /** Given to the last lines on their way when a grant or a report is looked for by its time. */
    private const MARGIN_MINUTES = 5;

    public function __construct(private readonly UsageLedger $ledger) {}

    /** After the recording's live transcript arrived, for the first time or again. */
    public function checkLines(CaptureSession $session): void
    {
        $this->settle($session->id, (int) $session->user_id, 0);
    }

    /** After [$report], a new report of live captions, was stored. */
    public function checkReport(UsageLedgerEntry $report): void
    {
        if ($report->use_case !== SttUseCase::LiveCaptions->value) {
            return;
        }
        $id = $report->capture_session_id;
        if ($id === null) {
            // It names no recording the server knows: only one with a row of ours can be the one it belongs to.
            $id = $report->device_id === null ? null : $this->countedAt($report->device_id, (int) $report->user_id, 'started_at', $report->occurred_at);
        }
        if ($id !== null) {
            $this->settle($id, (int) $report->user_id, $report->billable ? $report->billed_ms : 0);
        }
    }

    /** After [$grant], which no report came under, was charged as [$charge]. */
    public function checkCharge(SttGrant $grant, ?UsageLedgerEntry $charge): void
    {
        if ($charge === null || ! $charge->wasRecentlyCreated || $grant->kind !== SttGrants::KIND_CAPTIONS || $grant->device_id === null) {
            return;
        }
        $id = $this->countedAt($grant->device_id, $grant->user_id, 'created_at', $grant->minted_at);
        if ($id !== null) {
            $this->settle($id, $grant->user_id, $charge->billed_ms);
        }
    }

    /**
     * Writes, changes or removes the recording's row, under a lock on its person: a report and the lines may arrive at
     * the same moment. [$arrived]: what the report or charge that caused this just counted. A failure here never stops
     * what caused it; the next report or the lines sent again repair it.
     */
    private function settle(string $sessionId, int $userId, int $arrived): void
    {
        try {
            DB::transaction(function () use ($sessionId, $userId, $arrived): void {
                User::query()->whereKey($userId)->lockForUpdate()->value('id');
                $session = CaptureSession::query()->withoutGlobalScopes()->where('user_id', $userId)->find($sessionId);
                if (! $session instanceof CaptureSession) {
                    return;
                }
                $row = UsageLedgerEntry::query()->withoutGlobalScopes()->where('user_id', $userId)->where('report_id', UsageLedger::captionReportId($sessionId))->first();
                $times = self::lineTimes($session->liveTranscript()->first()?->segments ?? []);
                $grants = $this->grantsOf($session);
                if ($times === [] || $grants->isEmpty()) {
                    // The lines are gone (the recording was deleted), or its grants are (the device was removed, or they were
                    // deleted with age): what was counted from them, less what came since.
                    if ($row !== null && $arrived > 0) {
                        $this->ledger->recordCaptionTime($session, SttProviderKey::from($row->provider), max(0, $row->billed_ms - $arrived), $row->channels, $row->occurred_at, $row);
                    }

                    return;
                }
                // Each side by itself: in a part of the call only one of the two streams may have been open.
                $longest = min(self::lengthOf($session), (int) $grants->sum('length_seconds') * 1000);
                $heard = array_map(fn (array $lines): int => min($longest, self::covered($lines)), $times);
                rsort($heard);
                $heard = array_slice($heard, 0, (int) $grants->max('channels'));
                [$lines, $channels] = [array_sum($heard), count($heard)];
                $reported = $this->reportedFor($session, $grants);
                $slack = max(self::SLACK_MS * $channels, min(self::SLACK_MS * $channels * $grants->count(), (int) ($lines * self::SLACK_SHARE)));
                $missing = $lines - $reported > $slack ? $lines - $reported : 0;
                if ($missing > ($row->billed_ms ?? 0)) {
                    Log::notice('Live captions counted by the server: the app reported less than its lines show', [
                        'recording' => $session->id, 'lines_ms' => $lines, 'channels' => $channels, 'reported_ms' => $reported, 'counted_ms' => $missing,
                    ]);
                }
                $grant = $grants->sortByDesc('length_seconds')->firstOrFail();
                $this->ledger->recordCaptionTime($session, SttProviderKey::from($grant->provider), $missing, $channels, $grant->minted_at, $row);
            }, 3);
        } catch (Throwable $e) {
            Log::warning('Live captions not checked against their lines', ['recording' => $sessionId, 'error' => $e::class]);
        }
    }

    /**
     * Each channel's lines as [start, end] in milliseconds.
     *
     * @param  array<int, mixed>  $segments
     * @return array<int, list<array{0: int, 1: int}>>
     */
    private static function lineTimes(array $segments): array
    {
        $times = [];
        foreach ($segments as $line) {
            if (is_array($line) && is_numeric($line['start_ms'] ?? null) && is_numeric($line['end_ms'] ?? null)) {
                $times[(int) ($line['channel'] ?? 1)][] = [(int) $line['start_ms'], (int) $line['end_ms']];
            }
        }

        return $times;
    }

    /**
     * How much of the recording has lines of one side. Two lines at most JOINED_GAP_MS apart count with the time between
     * them.
     *
     * @param  list<array{0: int, 1: int}>  $times
     */
    public static function covered(array $times): int
    {
        sort($times);
        $sum = 0;
        $end = null;
        foreach ($times as [$from, $to]) {
            if ($end === null || $from - $end > self::JOINED_GAP_MS) {
                $sum += $to - $from;
                $end = $to;
            } elseif ($to > $end) {
                $sum += $to - $end;
                $end = $to;
            }
        }

        return $sum;
    }

    /**
     * The captions grants of paid engines the recording's device was given while it ran, by the server's own clock:
     * captions need the open recording (SttTokenController).
     *
     * @return Collection<int, SttGrant>
     */
    private function grantsOf(CaptureSession $session): Collection
    {
        if ($session->device_id === null) {
            return new Collection;
        }

        return SttGrant::query()->where('device_id', $session->device_id)->where('kind', SttGrants::KIND_CAPTIONS)
            ->whereBetween('minted_at', [$session->created_at, self::endOf($session, $session->created_at)])->orderBy('minted_at')->get()
            ->filter(fn (SttGrant $g): bool => ($provider = SttProviderKey::tryFrom($g->provider)) !== null && UsageLedger::isBillable($provider))->values();
    }

    /**
     * What was counted already, each channel's time added up: the recording's reports, and its grants' charges.
     *
     * @param  Collection<int, SttGrant>  $grants
     */
    private function reportedFor(CaptureSession $session, Collection $grants): int
    {
        $rows = fn () => UsageLedgerEntry::query()->withoutGlobalScopes()->where('user_id', $session->user_id)->where('billable', true)
            ->where('use_case', SttUseCase::LiveCaptions->value);
        $named = (int) $rows()->where('capture_session_id', $session->id)->where('source', UsageLedgerEntry::SOURCE_DEVICE)->sum('billed_ms');
        $charged = (int) $rows()->whereIn('report_id', $grants->map(fn (SttGrant $g): string => 'grant/'.$g->id)->all())->sum('billed_ms');
        // A report that names no recording, or one the server does not know, belongs to the one that ran then (countedAt):
        // from this one's start until its end, or until the device's next recording began.
        $next = CaptureSession::query()->withoutGlobalScopes()->where('device_id', $session->device_id)->where('user_id', $session->user_id)
            ->where('started_at', '>', $session->started_at)->min('started_at');
        $unnamed = (int) $rows()->whereNull('capture_session_id')->where('device_id', $session->device_id)->where('source', UsageLedgerEntry::SOURCE_DEVICE)
            ->whereBetween('occurred_at', [$session->started_at, self::endOf($session, $session->started_at)])
            ->when($next !== null, fn (Builder $q): Builder => $q->where('occurred_at', '<', $next))->sum('billed_ms');

        return $named + $charged + $unnamed;
    }

    /**
     * The recording of [$deviceId] that ran at [$at], if it has a row of ours: the last one that began before. [$clock]:
     * its start by the device's clock (`started_at`, for a report's time) or by the server's (`created_at`, for a grant's).
     */
    private function countedAt(string $deviceId, int $userId, string $clock, Carbon $at): ?string
    {
        $session = CaptureSession::query()->withoutGlobalScopes()->where('device_id', $deviceId)->where('user_id', $userId)
            ->where($clock, '<=', $at)->latest($clock)->first();
        if (! $session instanceof CaptureSession || $at->gt(self::endOf($session, $session->getAttribute($clock)))) {
            return null;
        }

        return UsageLedgerEntry::query()->withoutGlobalScopes()->where('user_id', $userId)->where('report_id', UsageLedger::captionReportId($session->id))->exists()
            ? $session->id : null;
    }

    /** When the recording ended, counted from [$begin] (its start by the device's clock or by the server's), with a margin. */
    private static function endOf(CaptureSession $session, Carbon $begin): Carbon
    {
        $end = $session->ended_at === null ? now() : $begin->copy()->addMilliseconds((int) max(0, $session->started_at->diffInMilliseconds($session->ended_at)));

        return $end->copy()->addMinutes(self::MARGIN_MINUTES);
    }

    /** The recording's own length; while it runs, how long it has run. */
    private static function lengthOf(CaptureSession $session): int
    {
        return $session->duration_ms ?? (int) max(0, $session->created_at->diffInMilliseconds(now()));
    }
}

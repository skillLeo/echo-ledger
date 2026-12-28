<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Models\AssistSession;
use App\Models\AssistSuggestion;
use App\Models\AssistTurn;
use App\Models\CaptureSession;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What a session heard of its own call. Computer apps up to 2.3.1 could send words of the NEXT call into it: its first
 * words while the files of the call before were still being written, and all of a call that took over from a voice note.
 * What is made from a session (the report with its follow-up message and the project's memory, an answer to a question)
 * reads it through here, so another person's words never reach it. The lines themselves stay stored as they came.
 *
 * Captions get no token before the server knows their recording. So all that came before it knew the next recording of the
 * same device is of the session's own call. After that a line is its own only when it surely is: a line has its time in
 * its recording, "when it came" minus "its end in the recording" is when that recording's clock began. The next one began
 * after the first one's last line, and as long after the first one as the computer's clock says. When the two cannot be
 * told apart, the line is left out: a last line of a call under half a minute. The summary, the facts and the hints say
 * nothing of whose words they were made, so those written since then are left out too.
 *
 * Only for a call of the computer app: a phone's lines start at 0 again whenever its captions open again in the same
 * call, and a phone never sends the next call's words. Practice has no recording.
 */
final class OwnCall
{
    /** A line may be this late, and its clock is still told from the next recording's. */
    private const LATE_SECONDS = 30;

    /** Lines of one call cross by some seconds: both sides speak at once, and one side's captions can open later. */
    private const CROSSING_MS = 20_000;

    /** So far back goes no line of a call but one that came very late. */
    private const FAR_BACK_MS = 60_000;

    /** The first recordings after it decide; the ones of months later need not be read. */
    private const LATER_LIMIT = 200;

    /** The times are whole seconds, of more than one machine. */
    private const SLACK_SECONDS = 3;

    /**
     * @param  Collection<int, AssistTurn>  $turns  its own lines, in the order they were said
     * @param  int  $stored  how many lines the session has in all
     * @param  int|null  $until  what was written from then on (Unix seconds) may know the next call; null: nothing does
     */
    private function __construct(public readonly Collection $turns, private readonly int $stored, private readonly AssistSession $session, private readonly ?int $until) {}

    public static function of(AssistSession $session): self
    {
        /** @var Collection<int, AssistTurn> $all */
        $all = $session->turns()->orderBy('id')->get()->toBase();
        [$own, $until] = $session->practice || $session->platform !== 'desktop' ? [$all, null] : self::split($session, $all);

        // Each number is read once: a long call has thousands of lines.
        $order = $own->map(fn (AssistTurn $turn): array => [$turn->start_ms, $turn->end_ms, $turn->id])->all();
        asort($order);

        return new self(collect(array_keys($order))->map(fn (int $i): AssistTurn => $own[$i]), $all->count(), $session, $until);
    }

    /** The summary written during the call, unless the next call may be in it. */
    public function summary(): ?string
    {
        return $this->isOwn($this->session->summary_at) ? $this->session->summary : null;
    }

    /** @return array<int, mixed> the facts noted during the call, unless the next call may be in them */
    public function facts(): array
    {
        return $this->isOwn($this->session->facts_at) ? $this->session->facts ?? [] : [];
    }

    /** @return Collection<int, AssistSuggestion> the hints shown during its own call */
    public function suggestions(): Collection
    {
        /** @var Collection<int, AssistSuggestion> $all */
        $all = $this->session->suggestions()->orderBy('id')->get()->toBase();

        return $all->filter(fn (AssistSuggestion $s): bool => $this->isOwn($s->created_at))->values();
    }

    /**
     * The report made before. When something of another call is left out here, it is taken over only if it was made from
     * the same (by this guard), as it may hold that call's words too.
     *
     * @param  array<string, mixed>|null  $report
     * @return array<string, mixed>|null
     */
    public function before(?array $report): ?array
    {
        $hints = $this->suggestions();
        $hasLeftOut = $this->turns->count() < $this->stored || $hints->count() < $this->session->suggestions()->count()
            || $this->summary() !== $this->session->summary || $this->facts() !== ($this->session->facts ?? []);
        $isSame = ($report['turns'] ?? null) === $this->turns->count()
            && count((array) ($report['suggestions'] ?? [])) === $hints->whereNotNull('text')->count()
            && (($report['facts'] ?? []) === []) === ($this->facts() === [])
            && (($report['running_summary'] ?? null) === null) === ($this->summary() === null);

        return $isSame || ! $hasLeftOut ? $report : null;
    }

    /** Whether what was written at [$at] knows its own call alone. */
    private function isOwn(?CarbonInterface $at): bool
    {
        return $this->until === null || ($at !== null && $at->getTimestamp() < $this->until);
    }

    /**
     * @param  Collection<int, AssistTurn>  $all  in the order they came
     * @return array{0: Collection<int, AssistTurn>, 1: int|null} its own lines, and $until
     */
    private static function split(AssistSession $session, Collection $all): array
    {
        $recording = $session->capture_session_id === null ? null
            : CaptureSession::query()->withoutGlobalScopes()->find($session->capture_session_id, ['id', 'started_at', 'created_at']);
        // When each line came and when the clock of its recording began at the latest (Unix seconds), and its end on that clock
        // (milliseconds). Read once: a long call has thousands of lines.
        $times = $all->map(function (AssistTurn $turn): array {
            $came = (int) $turn->created_at?->getTimestamp();

            return [$came, $came - intdiv($turn->end_ms, 1000), $turn->end_ms];
        });
        // Its own clock began at the latest when the server first heard of its recording, of the session, or of a line.
        $heard = $session->started_at->getTimestamp();
        $first = min($heard, $recording?->created_at?->getTimestamp() ?? $heard);
        $start = $recording?->started_at->getTimestamp();
        $later = self::later($session, $first);
        // One that is over and began before its own on the computer's clock: an older recording that was sent late, or the next
        // call after that clock was set back. Then the lines that came since tell.
        $next = $later->reject(fn (CaptureSession $r): bool => $r->ended_at !== null && $r->started_at->getTimestamp() < ($start ?? $heard));
        $lastCame = (int) $times->max(fn (array $time): int => $time[0]);
        $unsure = $later->diffKeys($next)->map(fn (CaptureSession $r): int => $r->created_at->getTimestamp())->filter(fn (int $at): bool => $at <= $lastCame)->min();
        $since = null;
        if ($next->isEmpty() || $unsure !== null) {
            [$all, $since] = self::splitByTheClockAlone($all, $times, $first, $unsure === null ? self::FAR_BACK_MS : self::CROSSING_MS, $unsure ?? 0);
        }
        if ($next->isEmpty()) {
            return [$all, $since];
        }
        $times = $times->intersectByKeys($all);
        $known = (int) $next->min(fn (CaptureSession $r): int => $r->created_at->getTimestamp());
        $nextStart = (int) $next->min(fn (CaptureSession $r): int => $r->started_at->getTimestamp());
        $before = $times->filter(fn (array $time): bool => $time[0] < $known);
        $first = min($first, $before->min(fn (array $time): int => $time[1]) ?? $first);
        // The next recording began after the first one, as the computer's clock says; in any case before the server knew it,
        // as that clock may have been set in between; and not before the last own line was said. A recording's clock leaves
        // its pauses out, so the lines of its last minute tell that one.
        $lastEnd = (int) $before->max(fn (array $time): int => $time[2]);
        $lastClock = (int) $before->filter(fn (array $time): bool => $time[2] > $lastEnd - self::FAR_BACK_MS)->min(fn (array $time): int => $time[1]);
        // When no line came before, nothing tells when its own clock began, and no later line can be told from the next call's.
        $nextClock = $before->isEmpty() ? PHP_INT_MIN : min($start === null ? $known : $first + $nextStart - $start, $known, $lastClock + intdiv($lastEnd, 1000)) - self::LATE_SECONDS;
        $own = $all->filter(fn (AssistTurn $turn, int $i): bool => $times[$i][0] < $known || $times[$i][1] < $nextClock);

        // Never the session's end instead: the session of an app that went silent is ended back in time.
        return [$own, min($since ?? $known, $known)];
    }

    /**
     * No next recording is known for sure. It may have been deleted for good since: then a line that goes back by $farBack or
     * more, on a clock that began after the last line before it, is of that one, and so is all that follows on such a clock.
     * What came before $from (Unix seconds) is its own in any case.
     *
     * @param  Collection<int, AssistTurn>  $all
     * @param  Collection<int, array{0: int, 1: int, 2: int}>  $times
     * @return array{0: Collection<int, AssistTurn>, 1: int|null}
     */
    private static function splitByTheClockAlone(Collection $all, Collection $times, int $first, int $farBack, int $from): array
    {
        $since = null;
        $latestStart = $lastEnd = 0;
        $own = $all->filter(function (AssistTurn $turn, int $i) use ($times, $farBack, $from, &$first, &$since, &$latestStart, &$lastEnd): bool {
            [$came, $began] = $times[$i];
            // No clock of a next call began before the last own line was said; the first of its lines may have been a slow one.
            $earliest = $first + intdiv($lastEnd, 1000) - self::SLACK_SECONDS;
            $isNew = $since === null ? $came >= $from && $turn->end_ms + $farBack <= $latestStart : $began >= $since - self::SLACK_SECONDS;
            if ($isNew && $began >= $earliest) {
                $since = min($since ?? $began, $began);

                return false;
            }
            $first = min($first, $began);
            $latestStart = max($latestStart, $turn->start_ms);
            $lastEnd = max($lastEnd, $turn->end_ms);

            return true;
        });

        return [$own, $since === null ? null : $since - self::SLACK_SECONDS];
    }

    /**
     * The recordings of the session's device that the server heard of after its own, by the server's time; no files brought in.
     *
     * @param  int  $heard  when the server first heard of its own recording
     * @return Collection<int, CaptureSession>
     */
    private static function later(AssistSession $session, int $heard): Collection
    {
        return $session->device_id === null ? collect() : CaptureSession::query()->withoutGlobalScopes()->where('device_id', $session->device_id)->whereNull('origin')
            ->when($session->capture_session_id !== null, fn (Builder $q) => $q->where('id', '!=', $session->capture_session_id))
            ->where('created_at', '>=', Carbon::createFromTimestamp($heard))
            ->orderBy('created_at')->limit(self::LATER_LIMIT)->get(['id', 'started_at', 'ended_at', 'created_at'])->toBase();
    }
}

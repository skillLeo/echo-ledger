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
 * its recording, "when it came" minus "its end in the recording" is when that recording's clock began, and the computer's
 * clock says how long after the first recording the next one began. When the two cannot be told apart, the line is left
 * out: a last line of a call under half a minute. The summary, the facts and the hints say nothing of whose words they
 * were made, so those written since then are left out too.
 *
 * Only for a call of the computer app: a phone's lines start at 0 again whenever its captions open again in the same
 * call, and a phone never sends the next call's words. Practice has no recording.
 */
final class OwnCall
{
    /** A line may be this late, and its clock is still told from the next recording's. */
    private const LATE_SECONDS = 30;

    /** Lines of one call cross by seconds: both sides speak at once, and the app sends its lines every 5 seconds. */
    private const FAR_BACK_MS = 60_000;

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
        // When each line came, and when the clock of its recording began at the latest (Unix seconds). A long call has thousands.
        $times = $all->map(function (AssistTurn $turn): array {
            $came = (int) $turn->created_at?->getTimestamp();

            return [$came, $came - intdiv($turn->end_ms, 1000)];
        });
        // Its own clock began at the latest when the server first heard of its recording, of the session, or of a line.
        $heard = $session->started_at->getTimestamp();
        $first = min($heard, $recording?->created_at?->getTimestamp() ?? $heard);
        $start = $recording?->started_at->getTimestamp() ?? $heard;
        $next = self::next($session, $first, $start);
        if ($next === null) {
            return self::splitByTheClockAlone($all, $times, $first);
        }
        [$known, $nextStart] = $next;
        $before = $times->filter(fn (array $time): bool => $time[0] < $known);
        $first = min($first, $before->min(fn (array $time): int => $time[1]) ?? $first);
        // The computer's clock may have been set in between: the next recording began before the server knew it, in any case.
        // When no line came before, nothing tells when its own clock began, and no later line can be told from the next call's.
        $nextClock = $before->isEmpty() ? PHP_INT_MIN : min($first + $nextStart - $start, $known) - self::LATE_SECONDS;
        $own = $all->filter(fn (AssistTurn $turn, int $i): bool => $times[$i][0] < $known || $times[$i][1] < $nextClock);

        // Never the session's end instead: the session of an app that went silent is ended back in time.
        return [$own, $known];
    }

    /**
     * No next recording is known. It may have been deleted for good since: then a line that goes back by a minute or more,
     * on a clock that began after the last line before it, is of that one, and so is all that follows on such a clock.
     *
     * @param  Collection<int, AssistTurn>  $all
     * @param  Collection<int, array{0: int, 1: int}>  $times
     * @return array{0: Collection<int, AssistTurn>, 1: int|null}
     */
    private static function splitByTheClockAlone(Collection $all, Collection $times, int $first): array
    {
        $since = null;
        $latestStart = $lastEnd = 0;
        $own = $all->filter(function (AssistTurn $turn, int $i) use ($times, &$first, &$since, &$latestStart, &$lastEnd): bool {
            $began = $times[$i][1];
            $goesBack = $turn->end_ms + self::FAR_BACK_MS <= $latestStart && $began >= $first + intdiv($lastEnd, 1000) - self::SLACK_SECONDS;
            if ($since === null ? $goesBack : $began >= $since - self::SLACK_SECONDS) {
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
     * The recordings of the session's device that the server heard of after its own, no files brought in: when it first
     * knew one, and the first start of one on the computer's clock (Unix seconds). That clock may have been set since, so
     * it only tells an older recording that was sent late: one that was over before its own began.
     *
     * @param  int  $heard  when the server first heard of its own recording
     * @param  int  $start  when its own began on the computer's clock
     * @return array{0: int, 1: int}|null
     */
    private static function next(AssistSession $session, int $heard, int $start): ?array
    {
        if ($session->device_id === null) {
            return null;
        }
        $later = CaptureSession::query()->withoutGlobalScopes()->where('device_id', $session->device_id)->whereNull('origin')
            ->when($session->capture_session_id !== null, fn (Builder $q) => $q->where('id', '!=', $session->capture_session_id))
            ->where('created_at', '>=', Carbon::createFromTimestamp($heard))
            ->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', Carbon::createFromTimestamp($start)));
        $known = (clone $later)->orderBy('created_at')->first(['id', 'created_at']);
        $began = (clone $later)->orderBy('started_at')->first(['id', 'started_at']);

        return $known === null || $began === null ? null : [$known->created_at->getTimestamp(), $began->started_at->getTimestamp()];
    }
}

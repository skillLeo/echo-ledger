<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Models\AssistSession;
use App\Models\AssistSuggestion;
use App\Models\AssistTurn;
use App\Models\CaptureSession;
use Carbon\CarbonInterface;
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

        return new self($own->sortBy([['start_ms', 'asc'], ['end_ms', 'asc'], ['id', 'asc']])->values(), $all->count(), $session, $until);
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
        $next = $recording === null || $session->device_id === null ? null : self::next($session->device_id, $recording);
        // Its own clock began at the latest when the server first heard of its recording, of the session, or of a line.
        $first = min($session->started_at->getTimestamp(), $recording?->created_at?->getTimestamp() ?? PHP_INT_MAX);
        if ($recording === null || $next === null) {
            return self::splitByTheClockAlone($all, $first);
        }
        [$known, $nextStart] = $next;
        $before = $all->filter(fn (AssistTurn $turn): bool => self::times($turn)[0] < $known);
        // No line tells when its clock began: then the computer's own time counts too, the earlier the safer.
        $first = min($first, $before->min(fn (AssistTurn $turn): int => self::times($turn)[1]) ?? $recording->started_at->getTimestamp());
        // The computer's clock may have been set in between: the next recording began before the server knew it, in any case.
        $nextClock = min($first + $nextStart - $recording->started_at->getTimestamp(), $known);
        $own = $all->filter(function (AssistTurn $turn) use ($known, $nextClock): bool {
            [$came, $began] = self::times($turn);

            return $came < $known || $began < $nextClock - self::LATE_SECONDS;
        });

        // Never the session's end instead: the session of an app that went silent is ended back in time.
        return [$own, $known];
    }

    /**
     * No next recording is known. It may have been deleted for good since: then a line that goes back by a minute or more,
     * on a clock that began after the last line before it, is of that one, and so is all that follows on such a clock.
     *
     * @param  Collection<int, AssistTurn>  $all
     * @return array{0: Collection<int, AssistTurn>, 1: int|null}
     */
    private static function splitByTheClockAlone(Collection $all, int $first): array
    {
        $since = null;
        $latestStart = $lastEnd = 0;
        $own = $all->filter(function (AssistTurn $turn) use (&$first, &$since, &$latestStart, &$lastEnd): bool {
            [, $began] = self::times($turn);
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

    /** @return array{0: int, 1: int} when [$turn] came, and when the clock of its recording began at the latest (Unix seconds) */
    private static function times(AssistTurn $turn): array
    {
        $came = (int) $turn->created_at?->getTimestamp();

        return [$came, $came - intdiv($turn->end_ms, 1000)];
    }

    /**
     * The recordings of the device after [$recording], no files brought in: when the server first knew one, and the first
     * start of one on the computer's clock (Unix seconds).
     *
     * @return array{0: int, 1: int}|null
     */
    private static function next(string $deviceId, CaptureSession $recording): ?array
    {
        $later = CaptureSession::query()->withoutGlobalScopes()->where('device_id', $deviceId)->where('started_at', '>', $recording->started_at)->whereNull('origin');
        $known = (clone $later)->orderBy('created_at')->first(['id', 'created_at']);
        $began = (clone $later)->orderBy('started_at')->first(['id', 'started_at']);

        return $known === null || $began === null ? null : [$known->created_at->getTimestamp(), $began->started_at->getTimestamp()];
    }
}

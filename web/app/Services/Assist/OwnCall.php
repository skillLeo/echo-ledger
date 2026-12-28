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
 * A line has its time in its recording, and the server knows when it came: "came" minus "its end in the recording" is
 * when that recording's clock began. A late line of the same call has the same beginning plus its delay. A line is of
 * another call when its clock began only after the last line of this one, and it came when the server already knew the
 * next recording of the same device (captions get no token before that). Should that recording be deleted for good since,
 * a line that goes back by a minute or more says it too. From then on everything on a new clock is left out, and so are
 * the summary, the facts and the hints written since.
 *
 * Only for a call of the computer app: a phone's lines start at 0 again whenever its captions open again in the same
 * call, and a phone never sends the next call's words. Practice has no recording.
 */
final class OwnCall
{
    /** Lines of one call cross by seconds: both sides speak at once, and the app sends its lines every 5 seconds. */
    private const FAR_BACK_MS = 60_000;

    /** The times are whole seconds, and a line needs a moment to come. */
    private const SLACK_SECONDS = 3;

    /** The live messages hear a line up to this long before it is stored here. */
    private const AHEAD_SECONDS = 5;

    /**
     * @param  Collection<int, AssistTurn>  $turns  its own lines, in the order they were said
     * @param  int|null  $since  when the next call's clock began (Unix seconds); null: nothing of another call came
     */
    private function __construct(public readonly Collection $turns, private readonly AssistSession $session, private readonly ?int $since) {}

    public static function of(AssistSession $session): self
    {
        /** @var Collection<int, AssistTurn> $all */
        $all = $session->turns()->orderBy('id')->get()->toBase();
        [$own, $since] = $session->practice || $session->platform !== 'desktop' ? [$all, null] : self::split($all, self::nextOpened($session));

        return new self($own->sortBy([['start_ms', 'asc'], ['end_ms', 'asc'], ['id', 'asc']])->values(), $session, $since);
    }

    /** The summary written during the call, unless the next call was heard by then. */
    public function summary(): ?string
    {
        return $this->isOwn($this->session->summary_at) ? $this->session->summary : null;
    }

    /** @return array<int, mixed> the facts noted during the call, unless the next call was heard by then */
    public function facts(): array
    {
        return $this->isOwn($this->session->facts_at) ? $this->session->facts ?? [] : [];
    }

    /** @return Collection<int, AssistSuggestion> the hints shown for its own lines */
    public function suggestions(): Collection
    {
        /** @var Collection<int, AssistSuggestion> $all */
        $all = $this->session->suggestions()->orderBy('id')->get()->toBase();

        return $all->filter(fn (AssistSuggestion $s): bool => $this->isOwn($s->created_at))->values();
    }

    /**
     * The report made before, unless it was made from other lines than its own (before this guard): its words are not
     * taken over then.
     *
     * @param  array<string, mixed>|null  $report
     * @return array<string, mixed>|null
     */
    public function before(?array $report): ?array
    {
        return $this->since === null || ($report['turns'] ?? null) === $this->turns->count() ? $report : null;
    }

    /** Whether what was written at [$at] knows its own call alone. */
    private function isOwn(?CarbonInterface $at): bool
    {
        return $this->since === null || ($at !== null && $at->getTimestamp() < $this->since - self::AHEAD_SECONDS);
    }

    /**
     * @param  Collection<int, AssistTurn>  $all  in the order they came
     * @return array{0: Collection<int, AssistTurn>, 1: int|null} its own lines, and when the next call's clock began
     */
    private static function split(Collection $all, ?int $nextOpened): array
    {
        $since = $first = null; // $first: when its own clock began, as its quickest line says
        $latestStart = $lastEnd = 0;
        $own = $all->filter(function (AssistTurn $turn) use ($nextOpened, &$since, &$first, &$latestStart, &$lastEnd): bool {
            $came = (int) $turn->created_at?->getTimestamp();
            $began = $came - intdiv($turn->end_ms, 1000);
            $isNewClock = $first === null || $began >= $first + intdiv($lastEnd, 1000) - self::SLACK_SECONDS;
            $goesBack = $turn->end_ms + self::FAR_BACK_MS <= $latestStart;
            if ($isNewClock && ($since !== null || $goesBack || ($nextOpened !== null && $came >= $nextOpened))) {
                $since = min($since ?? $began, $began);

                return false;
            }
            $first = min($first ?? $began, $began);
            $latestStart = max($latestStart, $turn->start_ms);
            $lastEnd = max($lastEnd, $turn->end_ms);

            return true;
        });

        return [$own, $since];
    }

    /**
     * When the server first heard of the next recording of the session's device: one that began after its own, no file
     * brought in. Both beginnings are the computer's clock, so a wrong clock changes nothing; the answer is the server's.
     */
    private static function nextOpened(AssistSession $session): ?int
    {
        if ($session->device_id === null || $session->capture_session_id === null) {
            return null;
        }
        $recordings = CaptureSession::query()->withoutGlobalScopes()->where('device_id', $session->device_id);
        $began = (clone $recordings)->whereKey($session->capture_session_id)->value('started_at');
        if ($began === null) {
            return null;
        }
        $next = $recordings->where('started_at', '>', $began)->whereNull('origin')->orderBy('created_at')->first(['id', 'created_at']);

        return $next?->created_at?->getTimestamp();
    }
}

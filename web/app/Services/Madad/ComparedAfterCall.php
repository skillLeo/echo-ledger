<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Jobs\CompareAfterCallJob;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Services\DoubleCheck;
use App\Services\InterfaceFlags;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\ShortNoteCheck;
use App\Services\Workspaces\TestWorkspaces;
use App\Support\FlagScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * What a call leaves for its person to check (docs/MADAD_API.md, MA-12): the best transcript beside what stood on the
 * screen (ToConfirm), at most five points. A point asks somebody to listen again. Nothing in a transcript is changed here,
 * and a point goes away when its person says which was right, or writes its line anew.
 *
 * The points stay in `meta` of the live transcript, so they go where it goes. They name the two runs that were compared:
 * another best transcript, or captions that are sent again, are compared again, and the answers given before are kept.
 *
 * @phpstan-type Point array{id: string, side: string, at_ms: int, kind: string, screen: string|null, transcript: string|null, why: string}
 * @phpstan-type Answer array{id: string, side: string, at_ms: int, kind: string, screen: string|null, transcript: string|null, right: string}
 * @phpstan-type Kept array{best?: string, live?: string, readable?: bool, lines?: bool, counted?: bool, points?: list<array{id: string, side: string, at_ms: int, kind: string, screen: string|null, transcript: string|null, why: string, line: string, more: int|null}>, answers?: list<Answer>}
 */
final class ComparedAfterCall
{
    /** The two are being compared, or the best transcript is still to come. */
    public const WAITING = 'waiting';

    public const DONE = 'done';

    /**
     * There is nothing to compare: no captions, no transcript, or one of them in letters or a language nobody here can read.
     * Also when it took too long and was ended.
     */
    public const NONE = 'none';

    /** Which of the two was right. */
    public const RIGHT = ['screen', 'transcript', 'neither'];

    private const META = 'to_confirm';

    /** A second engine that listens again gets this long. Then the points come without it. */
    private const SECOND_HEARING_MINUTES = 10;

    /** Two engines put the same words at most this far apart. */
    private const SAME_MS = 1000;

    /** What an answer keeps of its point, to find it again in another transcript. */
    private const ABOUT = ['id' => true, 'side' => true, 'at_ms' => true, 'kind' => true, 'screen' => true, 'transcript' => true];

    /** A line this near belongs to a point: the two engines never agree on where a line starts. */
    private const NEAR_MS = 2000;

    /** So many lines a long price can run on into. */
    private const RUNS_ON = 4;

    private const MOST_ANSWERS = 20;

    public function __construct(
        private readonly CallLines $lines,
        private readonly ShortNoteCheck $shortNotes,
        private readonly DoubleCheck $doubleCheck,
    ) {}

    /**
     * The points still open, for the person whose recording it is.
     *
     * @return array{state: string, points: list<Point>, answered: int}
     */
    public function of(CaptureSession $recording): array
    {
        [$live, $best] = self::transcripts($recording);
        $kept = self::kept($live);
        if ($live === null || $best?->status !== TranscriptStatus::Completed || ! self::isAbout($kept, $live, $best)) {
            $state = self::isToCome($recording, $live, $best) ? self::WAITING : self::NONE;
            // The lines of the call start this by themselves. Nobody did when there are none, or when another transcript became
            // the best one: so nothing has to listen to every transcript that is saved.
            if ($state === self::WAITING && $best?->status === TranscriptStatus::Completed && $this->isHeardOut($best)) {
                CompareAfterCallJob::dispatch($recording->id);
            }

            return ['state' => $state, 'points' => [], 'answered' => 0];
        }
        $answers = self::answersTo($kept['points'] ?? [], $kept['answers'] ?? []);
        $points = [];
        $answered = 0;
        foreach ($kept['points'] ?? [] as $point) {
            if (isset($answers[$point['id']])) {
                $answered++;
            } elseif (self::stillStands($point, $best->segments ?? [])) {
                $points[] = array_diff_key($point, ['line' => true, 'more' => true]);
            }
        }

        // "Nothing differs" is only said where the two could be compared.
        $isCompared = ($kept['readable'] ?? false) || ($kept['points'] ?? []) !== [];

        return ['state' => $isCompared ? self::DONE : self::NONE, 'points' => $points, 'answered' => $answered];
    }

    /**
     * Which was right at one point. The point goes away; with null it comes back.
     *
     * @return array{state: string, points: list<Point>, answered: int}
     */
    public function answer(CaptureSession $recording, string $id, ?string $right): array
    {
        $this->change($recording, function (array $kept) use ($id, $right): array {
            [$points, $answers] = [$kept['points'] ?? [], $kept['answers'] ?? []];
            $point = array_find($points, static fn (array $point): bool => $point['id'] === $id)
                ?? throw new ApiError(404, 'point_not_found', 'This point is not on the list any more.');
            $before = self::answersTo($points, $answers)[$id] ?? null;
            if ($before !== null) {
                unset($answers[$before]);
            }
            $new = $right === null ? [] : [[...array_intersect_key($point, self::ABOUT), 'right' => $right]];

            return ['answers' => array_slice([...array_values($answers), ...$new], -self::MOST_ANSWERS)] + $kept;
        });

        return $this->of($recording);
    }

    /**
     * Lays the best transcript beside the screen and keeps the points. The weekly numbers of the call are counted with it,
     * once in its life.
     *
     * @return bool false when the best transcript is still to come, or a second engine still listens: come again
     */
    public function compare(CaptureSession $recording): bool
    {
        [$live, $best] = self::transcripts($recording);
        if (! self::isToCome($recording, $live, $best) || ! self::isOpenFor($recording)) {
            return true;
        }
        if ($live?->status !== TranscriptStatus::Completed || $best?->status !== TranscriptStatus::Completed || ! $this->isHeardOut($best)) {
            return false;
        }
        $lines = $this->records($recording);
        $kept = self::kept($live);
        if (self::isAbout($kept, $live, $best) && ($lines === [] || ($kept['lines'] ?? false))) {
            return true;
        }
        $heard = $best->segments ?? [];
        $shown = $lines !== [] ? $lines : $live->segments ?? [];
        $points = array_map(static fn (array $point): array => self::point($point, $heard), ToConfirm::points($heard, $shown));
        // The same mistake twice at one moment is one question.
        $points = array_values(array_column($points, null, 'id'));
        $readable = ToConfirm::readable($heard) && ToConfirm::readable($shown);
        [$rows, $screen] = $lines === [] ? [[], []] : self::numbers($heard, $lines, $live->provider);

        $this->change($recording, static function (array $kept, Transcript $liveNow) use ($live, $best, $lines, $points, $readable, $rows, $screen, $recording): array {
            $now = Transcript::query()->whereKey($best->id)->where('kind', TranscriptKind::Final)->first(['id', 'completed_at']);
            // Another run became the best one meanwhile, the captions were sent again, or the lines came and were compared: the
            // later one counts.
            if (! $now instanceof Transcript || self::run($now) !== self::run($best) || self::run($liveNow) !== self::run($live) || ($lines === [] && ($kept['lines'] ?? false) && self::isAbout($kept, $live, $best))) {
                return $kept;
            }
            $isCounted = $kept['counted'] ?? false;
            if ($lines !== [] && ! $isCounted && ! TestWorkspaces::has($recording->workspace_id)) {
                CallNumbers::count($rows, $screen, $recording->started_at);
            }

            return ['best' => self::run($best), 'live' => self::run($live), 'readable' => $readable, 'lines' => $lines !== [], 'counted' => $isCounted || $lines !== [], 'points' => $points] + $kept;
        });

        return true;
    }

    /**
     * The comparison was ended after [$seconds]: these two are not laid beside each other again. What was found before stays,
     * and another transcript is compared as always, also one that came while this one ran.
     */
    public function tookTooLong(CaptureSession $recording, int $seconds): void
    {
        $this->change($recording, static function (array $kept, Transcript $live) use ($recording, $seconds): array {
            $best = $recording->finalTranscript()->first();
            $wasThere = static fn (?Transcript $one): bool => $one?->completed_at?->lte(now()->subSeconds($seconds)) ?? false;
            if ($best === null || ! $wasThere($best) || ! $wasThere($live) || self::isAbout($kept, $live, $best)) {
                return $kept;
            }

            return ['best' => self::run($best), 'live' => self::run($live), 'readable' => false, 'lines' => true, 'points' => []] + $kept;
        });
    }

    // ---- The two transcripts --------------------------------------------------------------------------------------

    /** @return array{Transcript|null, Transcript|null} what stood there live, and the best one */
    private static function transcripts(CaptureSession $recording): array
    {
        // The recording is given to it: a job has nobody signed in for whom it could be looked up.
        return [$recording->liveTranscript()->first(), $recording->finalTranscript()->first()?->setRelation('captureSession', $recording)];
    }

    /** One run of an engine: the same row is written again when a recording is transcribed anew, or its captions are sent again. */
    private static function run(Transcript $transcript): string
    {
        return $transcript->id.'@'.($transcript->completed_at?->getTimestamp() ?? 0);
    }

    /** @param  Kept  $kept */
    private static function isAbout(array $kept, Transcript $live, Transcript $best): bool
    {
        return [$kept['live'] ?? null, $kept['best'] ?? null] === [self::run($live), self::run($best)];
    }

    private static function isToCome(CaptureSession $recording, ?Transcript $live, ?Transcript $best): bool
    {
        return $recording->transcribe && $live !== null && ! in_array(($best ?? $live)->status, [TranscriptStatus::Failed, TranscriptStatus::AwaitingDevice], true);
    }

    /** A second engine marks the words it heard otherwise, and an unsure word proves nothing. */
    private function isHeardOut(Transcript $best): bool
    {
        return isset($best->meta['short_check']) || isset($best->meta['double_check'])
            || $best->completed_at === null || $best->completed_at->lt(now()->subMinutes(self::SECOND_HEARING_MINUTES))
            || (! $this->shortNotes->wanted($best) && ! $this->doubleCheck->wanted($best));
    }

    /** Asked in a job, where nobody is signed in: the flag of the person whose recording it is. */
    private static function isOpenFor(CaptureSession $recording): bool
    {
        return app(InterfaceFlags::class)->decide('md_window', new FlagScope((int) $recording->user_id, $recording->workspace_id, false));
    }

    /** @return list<array<string, mixed>> none when they cannot be opened: the captions themselves are still there */
    private function records(CaptureSession $recording): array
    {
        try {
            return $this->lines->of($recording);
        } catch (Throwable $e) {
            Log::warning('The lines of a call could not be opened', ['recording' => $recording->id, 'error' => $e::class]);

            return [];
        }
    }

    /**
     * For the weekly table: how often the first ear was right by itself, and the screen where it said "clear".
     *
     * @param  array<mixed>  $best
     * @param  list<array<string, mixed>>  $lines
     * @return array{list<array<string, string|int>>, list<array<string, string|int>>}
     */
    private static function numbers(array $best, array $lines, string $provider): array
    {
        $rows = [];
        // Only the streams of a translated call are this engine's for certain.
        if ($provider === 'soniox' && array_any($lines, static fn (array $line): bool => isset($line['translation']))) {
            $heard = [];
            foreach ($lines as $line) {
                $text = $line['heard']['text'] ?? '';
                // All it heard is taken at its word, so every fact in the line counts.
                $whole = [['kind' => 'number', 'state' => 'clear', 'in_shown' => [0, intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2)]]];
                $heard[] = ['text' => $text, 'state' => 'clear', 'facts' => $whole] + array_intersect_key($line, ['side' => true, 'start_ms' => true, 'end_ms' => true, 'lang' => true]);
            }
            foreach (ToConfirm::counts($best, $heard) as $count) {
                $rows[] = ['language' => $count['language'], 'engine' => 'soniox-rt-v6', 'job' => 'ear1',
                    'final_checked' => $count['clear_checked'], 'final_same' => $count['clear_checked'] - $count['clear_wrong']];
            }
        }

        return [$rows, ToConfirm::counts($best, $lines)];
    }

    // ---- The points ----------------------------------------------------------------------------------------------

    /**
     * @param  array{side: string, at_ms: int, kind: string, screen: string|null, best: string|null, why: string}  $found
     * @param  array<mixed>  $best
     * @return array{id: string, side: string, at_ms: int, kind: string, screen: string|null, transcript: string|null, why: string, line: string, more: int|null}
     */
    private static function point(array $found, array $best): array
    {
        $more = $found['best'] === null ? null : array_find(range(0, self::RUNS_ON), static fn (int $more): bool => self::stands($found['best'], self::near($best, $found['at_ms'], $more)));

        return [
            // It stands in addresses, and those in logs: without the key nobody finds the words behind it.
            'id' => substr(hash_hmac('sha256', 'to-confirm|'.json_encode($found), (string) config('app.key')), 0, 16),
            'side' => $found['side'], 'at_ms' => $found['at_ms'], 'kind' => $found['kind'],
            'screen' => $found['screen'], 'transcript' => $found['best'], 'why' => str_replace(' ', '_', $found['why']),
            'line' => self::mark(self::near($best, $found['at_ms'], $more ?? 0)), 'more' => $more,
        ];
    }

    /**
     * Which answer belongs to which point: the one that was given to it. When another engine wrote the call, an old answer
     * goes to the nearest point where both say what they said then, and never to more than one: so nobody is asked twice
     * for other words, and no wrong price is gone before anybody saw it.
     *
     * @param  list<Point>  $points
     * @param  list<Answer>  $answers
     * @return array<string, int> the place in [$answers] by the point's id
     */
    private static function answersTo(array $points, array $answers): array
    {
        $ids = array_column($points, 'id');
        $of = [];
        $near = [];
        foreach ($answers as $n => $answer) {
            if (in_array($answer['id'], $ids, true)) {
                $of[$answer['id']] = $n;

                continue;
            }
            foreach ($points as $point) {
                if (self::isSamePlace($point, $answer)) {
                    $near[] = [abs($answer['at_ms'] - $point['at_ms']), $point['id'], $n];
                }
            }
        }
        // The closest pair first, so no answer takes the place that belongs to another one.
        usort($near, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($near as [, $id, $n]) {
            if (! isset($of[$id]) && ! in_array($n, $of, true)) {
                $of[$id] = $n;
            }
        }

        return $of;
    }

    /**
     * An answer is about the two texts its person saw: with a third price at the same place they are asked again.
     *
     * @param  Point  $point
     * @param  Answer  $answer
     */
    private static function isSamePlace(array $point, array $answer): bool
    {
        return $answer['side'] === $point['side'] && $answer['kind'] === $point['kind'] && abs($answer['at_ms'] - $point['at_ms']) <= self::SAME_MS
            && self::saysTheSame($answer['screen'], $point['screen']) && self::saysTheSame($answer['transcript'], $point['transcript']);
    }

    /** "15,000 riyals" and "fifteen thousand riyals". */
    private static function saysTheSame(?string $one, ?string $other): bool
    {
        if ($one === null || $other === null || $one === $other) {
            return $one === $other;
        }
        [$one, $other] = [KeyFacts::read($one), KeyFacts::read($other)];

        return count($one) === 1 && count($other) === 1 && KeyFacts::same($one[0], $other[0]);
    }

    /**
     * Whether nobody wrote the words of a point anew since. Other words of its line may change: a name put right says
     * nothing about the price behind it.
     *
     * @param  array{at_ms: int, transcript: string|null, line: string, more: int|null, ...}  $point
     * @param  array<mixed>  $best
     */
    private static function stillStands(array $point, array $best): bool
    {
        $near = self::near($best, $point['at_ms'], $point['more'] ?? 0);

        // Without words in the transcript, or where they never stood like this ("sixty, um, five"), its lines have to be the same.
        return $point['transcript'] === null || $point['more'] === null ? self::mark($near) === $point['line'] : self::stands($point['transcript'], $near);
    }

    /** @param  array<int, string>  $texts */
    private static function stands(string $words, array $texts): bool
    {
        return array_any($texts, static fn (string $text): bool => str_contains($text, self::plain($words)));
    }

    /**
     * What was said around a moment, the lines of each channel as one text: a price can start in one line and end in the next.
     * A long one can end much later: then the next [$more] lines of the channel belong to it too.
     *
     * @param  array<mixed>  $best
     * @return array<int, string>
     */
    private static function near(array $best, int $at, int $more): array
    {
        $rows = array_filter($best, static fn (mixed $row): bool => is_array($row) && is_string($row['text'] ?? null));
        usort($rows, static fn (array $a, array $b): int => (int) ($a['start_ms'] ?? 0) <=> (int) ($b['start_ms'] ?? 0));
        $texts = $after = [];
        foreach ($rows as $row) {
            $channel = (int) ($row['channel'] ?? 1);
            $isNear = (int) ($row['start_ms'] ?? 0) - self::NEAR_MS <= $at && (int) ($row['end_ms'] ?? 0) + self::NEAR_MS >= $at;
            if ($isNear || (isset($texts[$channel]) && ($after[$channel] = ($after[$channel] ?? 0) + 1) <= $more)) {
                $texts[$channel] = self::plain(($texts[$channel] ?? '').' '.$row['text']);
            }
        }

        return $texts;
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_scrub($text, 'UTF-8')));
    }

    /** @param  array<int, string>  $texts */
    private static function mark(array $texts): string
    {
        return substr(hash('sha256', implode("\n", $texts)), 0, 16);
    }

    // ---- Where they stay -----------------------------------------------------------------------------------------

    /** @return Kept */
    private static function kept(?Transcript $live): array
    {
        return (array) ($live->meta[self::META] ?? []);
    }

    /**
     * Changes what is kept with the live transcript, one after the other. The recording itself stays as it is: for the apps
     * nothing of it is new.
     *
     * @param  callable(Kept, Transcript): Kept  $change  gets what is kept now, and the row it is kept in
     */
    private function change(CaptureSession $recording, callable $change): void
    {
        try {
            DB::transaction(static function () use ($recording, $change): void {
                $live = $recording->liveTranscript()->lockForUpdate()->first();
                if (! $live instanceof Transcript) {
                    return;
                }
                $kept = $change(self::kept($live), $live);
                CaptureSession::withoutTouching(static fn (): bool => $live->forceFill(['meta' => [...($live->meta ?? []), self::META => $kept]])->save());
            }, attempts: 3);
        } catch (QueryException $e) {
            // Its text would carry words of the call into the log.
            throw new RuntimeException('The points of a call could not be kept (database error '.$e->getCode().').');
        }
    }
}

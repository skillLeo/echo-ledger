<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SessionStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Transcript;
use App\Models\User;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\Reading\CallReader;
use App\Services\Madad\Reading\ReadForFacts;
use App\Services\Madad\Reading\ReadingCredits;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Old calls as a source of a file (docs/MADAD_API.md, MM-15c): what reading them costs, the yes to that very sum, how far it
 * is, and which voice of a recording is the person's. The app's addresses and the page of the website ask the same here.
 *
 * Nothing is read and nothing is paid without a yes to a sum. A recording whose two voices nobody can tell apart is asked
 * about while it still waits, so that it is read and paid once.
 *
 * @phpstan-type Price array{calls: int, minutes: int, usd: float}
 * @phpstan-type Said array{text: string, language: string|null, at_ms: int}
 * @phpstan-type Question array{recording_id: string, name: string, at: string, usd: float, voices: list<array{voice: string, lines: list<Said>}>}
 * @phpstan-type Shown array{price: Price, offer: Price|null, credits_left_usd: float, left_out: int, too_long: int, done: int, waiting: int, asked: bool, failed: list<array{why: string, calls: int}>, waits_for: string|null, questions: list<Question>, off: array{code: string, message: string}|null}
 */
final readonly class OldCalls
{
    /** Why a call could not be read, in one of three words an app has a sentence for. */
    private const WHY = ['refused' => 'refused', 'words' => 'refused'];

    /** What a person tells two voices apart by: two lines of each, not "yes" or "hello". */
    private const LINES = 2;

    private const WORDS = 4;

    private const LETTERS = 140;

    private function __construct(private Client $file, private User $person, private ProjectFacts $door, private ReadForFacts $reading, private ReadingCredits $credits) {}

    /** Those of [$file], for its own person only: the caller has checked who asks. */
    public static function of(Client $file, User $person): self
    {
        return new self($file, $person, ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id), app(ReadForFacts::class), app(ReadingCredits::class));
    }

    /** @return Shown */
    public function shown(): array
    {
        $done = $waiting = 0;
        $failed = [];
        $waitsFor = null;
        $unread = $this->reading->unread($this->file);
        $tooLong = array_values(array_diff(array_column($this->door->unreadCalls(), 'capture_session_id'), array_column($unread, 'capture_session_id')));
        $unread = array_column($unread, 'ms');
        foreach ($this->door->howFar($tooLong) as ['state' => $state, 'reason' => $reason, 'calls' => $calls]) {
            // Corrected words are looked at again by code: the call was read. Without a day it was never asked for. One of
            // `too_long` is only that, whatever stopped it.
            if (in_array($state, ['waiting', 'reading'], true) && $reason !== 'edited') {
                $waiting += $calls;
                $waitsFor = ['money' => 'credits', 'key' => 'ai', LanguageSwitch::REASON => 'ai'][$reason] ?? $waitsFor;
            } elseif ($state === 'failed' && $reason !== 'stopped') {
                $why = self::WHY[$reason] ?? 'try_again';
                $failed[$why] = ($failed[$why] ?? 0) + $calls;
            } elseif ($state !== 'failed' && $reason !== 'date') {
                $done += $calls;
            }
        }
        $refusal = $this->refusal($unread);
        $left = $this->left();
        $asked = $this->asksAlready();

        return [
            'price' => ReadForFacts::priceFor($unread),
            'offer' => $refusal !== null || $asked ? null : self::offer($unread, $this->pays()),
            'credits_left_usd' => $left,
            'left_out' => $this->leftOut(),
            'too_long' => count($tooLong),
            'done' => $done,
            'waiting' => $waiting,
            'asked' => $asked,
            'failed' => array_map(static fn (string $why, int $calls): array => ['why' => $why, 'calls' => $calls], array_keys($failed), array_values($failed)),
            'waits_for' => $waitsFor,
            'questions' => $this->questions(),
            'off' => $refusal === null ? null : ['code' => $refusal->apiCode(), 'message' => $refusal->said()],
        ];
    }

    /**
     * The yes: the [$calls] newest ones for [$usd], as the person saw them. When they cost more by now nothing is read.
     *
     * @throws ApiError 409 price_changed with the new `offer`, or why nothing can be read now
     */
    public function read(int $calls, float $usd): void
    {
        $refusal = $this->refusal();
        if ($refusal !== null) {
            throw $refusal;
        }
        // Two devices at the same moment: the second one waits here until it sees what the first one asked for.
        try {
            Cache::lock('madad-old-calls:'.$this->file->id, 30)->block((int) config('madad.MM-15c.wait_seconds'), fn () => $this->readNow($calls, $usd));
        } catch (LockTimeoutException) {
            throw new ApiError(409, 'busy', 'These calls are being prepared. Try again in a moment.');
        }
    }

    private function readNow(int $calls, float $usd): void
    {
        $unread = array_column($this->reading->unread($this->file), 'ms');
        // Another device was first: its calls wait already, or the last of them is read now. A second yes adds nothing.
        if ($this->asksAlready() || ($unread === [] && $this->shown()['waiting'] > 0)) {
            return;
        }
        $offer = self::offer($unread, $this->pays());
        if ($offer === null || $calls > $offer['calls'] || $this->reading->readOld($this->file, $this->person, $usd, $calls) === null) {
            throw $this->priceChanged($offer);
        }
    }

    /** Old calls wait that somebody said yes to. A call that ended just now waits too, and nobody was asked about it. */
    private function asksAlready(): bool
    {
        return $this->door->asksForOld(self::old());
    }

    /** Those that wait do so no more. What was read stays, and the one that is read now is finished. */
    public function stop(): void
    {
        $this->door->stopWaiting(self::old());
    }

    private static function old(): Carbon
    {
        return now()->subDays(ReadForFacts::NEW_DAYS);
    }

    /**
     * "Which one is you?": the label of a voice, or null for "Not sure". A call that was read already is read once more with
     * the answer, for the [$usd] the person saw beside the question; one that still waits costs nothing more.
     *
     * @throws ApiError
     */
    public function answer(CaptureSession $recording, ?string $voice, float $usd): void
    {
        $words = $recording->finalTranscript()->first();
        if ($words === null || $words->capture_session_id !== $recording->id) {
            throw self::nothingToAsk();
        }
        $state = fn (): ?string => $this->door->sourceStates()['transcripts'][$words->id] ?? null;
        if (! in_array($state(), ['waiting', 'reading', 'read'], true) || ! in_array($voice, [null, ...CallReader::voices($words->segments ?? [])], true)) {
            throw self::nothingToAsk();
        }
        if ($voice === null) {
            $this->door->cannotSay($recording->id, $words->id);

            return;
        }
        // The same answer again: it was lost on the way, or another device gave it. And one that still waits costs nothing.
        if ($this->door->mySpeaker($recording->id, $words->id) === $voice || $this->reading->iAm($recording, $voice, again: false)) {
            return;
        }
        if ($state() !== 'reading') {
            $refusal = $this->refusal();
            if ($refusal !== null) {
                throw $refusal;
            }
            if (! $this->reading->canReadAgain($recording, $words)) {
                throw new ApiError(409, 'too_long', 'This call is too long to be read once more. What was read stays.');
            }
            if (self::again($recording) > $usd) {
                throw $this->priceChanged(null);
            }
            if ($this->reading->iAm($recording, $voice)) {
                return;
            }
        }
        throw new ApiError(409, 'being_read', 'This call is being read right now. Answer again when it is done.');
    }

    /**
     * Why no call of this file can be read now, or null. The words are for the person.
     *
     * @param  list<int>|null  $unread  how long each unread call is, when that was looked up already
     */
    private function refusal(?array $unread = null): ?ApiError
    {
        $why = $this->credits->whyNot($this->file, 'AI notes are off for this project. Turn them on to read its calls.');
        $newest = array_slice($unread ?? array_column($this->reading->unread($this->file), 'ms'), 0, 1);
        // The credits pay the newest call, and Madad's own month does not: nobody is told that credits are missing.
        $isMonth = $why === null && $newest !== [] && self::offer($newest, $this->left()) !== null && self::offer($newest, $this->pays()) === null;

        return $isMonth ? new ApiError(403, 'ai_budget_reached', Spending::USED_UP) : $why;
    }

    /** What the credits and Madad's own month (Spending) both hold, in USD. */
    private function pays(): float
    {
        return min($this->left(), $this->credits->ofMonth($this->file));
    }

    /**
     * The newest calls one yes can be for: as many as the month's credits pay, and never more than a list somebody can see
     * the end of. Null when not even one fits, or none is left.
     *
     * @param  list<int>  $unread  how long each unread call is, the newest first
     * @return Price|null
     */
    private static function offer(array $unread, float $left): ?array
    {
        for ($calls = min(count($unread), (int) config('madad.MM-15c.most_calls')); $calls > 0; $calls--) {
            $price = ReadForFacts::priceFor(array_slice($unread, 0, $calls));
            if ($price['usd'] <= $left) {
                return $price;
            }
        }

        return null;
    }

    /** Recordings that were uploaded or sent: nobody knows their day, and without it no price has its place. */
    private function leftOut(): int
    {
        return CaptureSession::acrossPeople()->where(['client_id' => $this->file->id, 'workspace_id' => $this->file->workspace_id, 'user_id' => $this->file->user_id])
            ->where('status', SessionStatus::Completed)->whereNotNull('origin')->count();
    }

    private function left(): float
    {
        return $this->credits->left($this->file);
    }

    /** @param  Price|null  $offer */
    private function priceChanged(?array $offer): ApiError
    {
        return new ApiError(409, 'price_changed', 'The price changed, so nothing was read. Look at the new one first.', ['offer' => $offer]);
    }

    private static function nothingToAsk(): ApiError
    {
        return new ApiError(422, 'no_such_voice', 'This recording has no such voice. Open the page again.');
    }

    /** What it costs to read [$recording] once more. */
    private static function again(CaptureSession $recording): float
    {
        return ReadForFacts::priceFor([ProjectFacts::length($recording)])['usd'];
    }

    /**
     * First those that wait, because an answer now saves a second reading; then those that were read without knowing.
     *
     * @return list<Question>
     */
    private function questions(): array
    {
        $read = $this->door->askWho();
        $most = (int) config('madad.MM-15c.questions');
        $questions = [];
        foreach ([...$this->door->askedNext(10), ...$read] as $id) {
            $question = count($questions) < $most ? $this->question($id, wasRead: in_array($id, $read, true)) : null;
            if ($question !== null) {
                $questions[] = $question;
            }
        }

        return $questions;
    }

    /** @return Question|null */
    private function question(string $recordingId, bool $wasRead): ?array
    {
        $recording = CaptureSession::acrossPeople()->whereKey($recordingId)
            ->where(['client_id' => $this->file->id, 'workspace_id' => $this->file->workspace_id, 'user_id' => $this->file->user_id])->first();
        $words = $recording?->finalTranscript()->first();
        // An answer that would be paid and not reach the end is not asked for: what was read stays.
        if ($recording === null || $words === null || ! self::hasTwo($words) || ($wasRead && ! $this->reading->canReadAgain($recording, $words))) {
            return null;
        }
        $lines = array_filter(Lines::ofCall($words->segments ?? []), static fn (Line $line): bool => $line->clear);

        return ['recording_id' => $recording->id, 'name' => $recording->displayTitle(), 'at' => $recording->started_at->toIso8601String(), 'usd' => $wasRead ? self::again($recording) : 0.0,
            'voices' => array_map(static fn (string $voice): array => ['voice' => $voice, 'lines' => self::said($lines, $voice)], CallReader::voices($words->segments ?? []))];
    }

    /** Whether there is something to ask. Kept for a day without a word of the call: the page looks every few seconds. */
    private static function hasTwo(Transcript $words): bool
    {
        return Cache::remember('madad-two-voices:'.$words->id.':'.$words->updated_at?->getTimestamp(), now()->addDay(), static fn (): bool => CallReader::voices($words->segments ?? []) !== []);
    }

    /**
     * The first lines of [$voice] that say something, in the order they were said.
     *
     * @param  array<int, Line>  $lines
     * @return list<Said>
     */
    private static function said(array $lines, string $voice): array
    {
        $words = static fn (Line $line): int => count(preg_split('/\s+/u', trim($line->text)) ?: []);
        $own = array_values(array_filter($lines, static fn (Line $line): bool => $line->speaker === $voice));
        $long = array_slice(array_values(array_filter($own, static fn (Line $line): bool => $words($line) >= self::WORDS)), 0, self::LINES);
        if (count($long) < self::LINES) {
            usort($own, static fn (Line $a, Line $b): int => $words($b) <=> $words($a));
            $long = array_slice($own, 0, self::LINES);
            usort($long, static fn (Line $a, Line $b): int => $a->index <=> $b->index);
        }

        return array_map(static fn (Line $line): array => ['text' => Str::limit(trim($line->text), self::LETTERS, '…'), 'language' => $line->language ?? $line->lang(), 'at_ms' => (int) $line->startMs], $long);
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RecordingRole;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\DoubleCheckJob;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Models\Transcript;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Usage\AiOff;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use App\Stt\AssemblyAiClips;
use App\Stt\Audio\AudioPrep;
use App\Stt\Contracts\ClipTranscriber;
use App\Stt\Data\Word;
use App\Stt\Drivers\GroqWhisperDriver;
use App\Stt\Exceptions\ProviderBusy;
use App\Stt\GroqPacer;
use App\Stt\LanguageRouter;
use App\Stt\SameLine;
use App\Stt\SttManager;
use App\Support\HindiLetters;
use App\Support\UrduText;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Double-check (since v1.2, off by default): a second engine listens again to the lines the first one was not sure
 * of. Each such line is cut from its speaker's audio and sent on its own; when the two engines disagree, the second
 * one's words are kept beside the line (`check`) and every app shows them under it. Nothing is merged: the transcript
 * text stays the first engine's. What a clip costs is in the usage ledger, in rows of its own, before the next one is sent.
 *
 * Two texts that are nearly the same can still have another number, day or "not" in them ("by 21 August", "by 25 August"). Then the
 * second one stays with the line too, under a key of its own (SECOND_READING) that only Madad reads: no transcript, in an app, on
 * a page or in a file, has it. Madad's answer page may quote it, always as "not sure".
 *
 * An engine without room for all lines (Groq's limits, App\Stt\GroqPacer) hears the rest later: what was heard is saved, and the
 * check is queued again for the lines that are left (LEFT), never later than WAIT_MINUTES after the first try. When there is no room for
 * longer than that, the next ready engine of CHECKERS takes them. The job itself never waits: its worker also makes everybody's
 * transcripts. For the same reason AssemblyAI, however slow it is, has a job for HOLD_SECONDS at most. `meta.double_check` says how
 * many lines were heard, and a line that nobody heard again stays in doubt for Madad (NOT_HEARD). So does one for which an engine
 * wrote other words than the line has ("Thank you for watching."): App\Stt\SameLine.
 *
 * @phpstan-type Left array{run: string, token: string|null, first_at: int, rounds: int, lines: array<int, string>, asked: array<int, array{of: string, job: string, until: int}>, lost?: int, of: int, beyond: int, provider: string|null, checked: int, disagreements: int, failed: int}
 * @phpstan-type Note array{of: string, isHeard: bool, key: string|null, value: array<string, string>}
 */
final class DoubleCheck
{
    /** At most this many lines per transcript are heard again. */
    public const MAX_LINES = 12;

    /** A clip is at most this long; shorter lines than [MIN_LINE_MS] are not worth a request. */
    public const MAX_CLIP_S = 30.0;

    public const MIN_LINE_MS = 400;

    /** Audio around the line, so its first and last words are not cut. */
    public const PAD_S = 0.3;

    /** Two texts agree when at least this share of their words match (after folding spelling and punctuation). */
    public const AGREE_AT = 0.8;

    /** The key of a line for what the second engine heard where only a number, a day, a time or a "not" is different. */
    public const SECOND_READING = 'second_reading';

    /** The key of an unsure line, for Madad only, that no second engine has heard for sure, also of one behind the first MAX_LINES: true. */
    public const NOT_HEARD = 'not_heard_again';

    /**
     * The key in `meta` for a check that is not over: what was done so far and the lines that are left, each with a hash of its
     * text (never its words), also those that an engine was sent and has not answered yet (`asked`). `token` names the job that
     * goes on with it, and is null while one is at work.
     */
    public const LEFT = 'double_check_left';

    /** No line waits longer than this after the first try. */
    public const WAIT_MINUTES = 15;

    /** So often one check is queued again at most: a queue that knows no delay would go on without an end. */
    private const MAX_ROUNDS = 60;

    /** An engine that does not answer at once (AssemblyAiClips) is asked for its answers after so many seconds, by another job. */
    private const ASK_SECONDS = 30;

    /**
     * AssemblyAI has one job for so many seconds at most, for what is asked and what is sent together; the next job goes on with the rest.
     * Nothing is begun that could need longer than what is left, so no line is lost because a job was over.
     */
    private const HOLD_SECONDS = 38;

    /** An engine that refuses for its limits and does not say for how long is asked again after so many seconds. */
    private const BUSY_SECONDS = 60;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly SttManager $stt,
        private readonly LanguageRouter $router,
        private readonly AudioPrep $prep,
        private readonly ChunkedUploadService $uploads,
        private readonly UsageLedger $ledger,
        private readonly CredentialVault $vault,
        private readonly GroqPacer $pacer,
        private readonly AssemblyAiClips $clips,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get('accuracy.double_check', false);
    }

    /** Since v1.4: recordings filed under a client are double-checked even with the general switch off (on by default). */
    public function enabledForClients(): bool
    {
        return (bool) $this->settings->get('accuracy.double_check_clients', true);
    }

    /** Whether a finished transcript should be double-checked now. */
    public function wanted(Transcript $transcript): bool
    {
        return $transcript->kind === TranscriptKind::Final && $transcript->status === TranscriptStatus::Completed
            && self::linesToCheck($transcript->segments ?? []) !== [] && $this->isOnFor($transcript);
    }

    private function isOnFor(Transcript $transcript): bool
    {
        $forClient = $this->enabledForClients()
            && CaptureSession::query()->withoutGlobalScopes()->whereKey($transcript->capture_session_id)->whereNotNull('client_id')->exists();

        return ($this->enabled() || $forClient) && self::entitled($transcript);
    }

    /**
     * Whether the person whose recording it is has the double-check (since v1.6, the plan's `double_check`, also for
     * the short-note check): it costs a second engine's minutes.
     */
    public static function entitled(Transcript $transcript): bool
    {
        $session = CaptureSession::acrossPeople()->withTrashed()->find($transcript->capture_session_id, ['id', 'workspace_id', 'user_id']);

        return $session instanceof CaptureSession && app(PlanLimits::class)->allows($session->workspace_id, 'double_check', $session->user_id);
    }

    /** Who listens again, in order: Whisper on Groq, else Soniox (when Whisper wrote the transcript, or Groq has no key), else ElevenLabs while it may hear customers. */
    public const CHECKERS = [SttProviderKey::Groq, SttProviderKey::Soniox, SttProviderKey::ElevenLabs];

    /** The engine that listens again: the first of CHECKERS with a key that did not write the transcript; null without one. */
    public function checkerFor(Transcript $transcript): ?SttProviderKey
    {
        return $this->checkersFor($transcript)[0] ?? null;
    }

    /** @return list<SttProviderKey> all of CHECKERS that may hear this one, in their order: never the one that wrote it */
    private function checkersFor(Transcript $transcript): array
    {
        $first = $transcript->providerKey();

        return array_values(array_filter(self::CHECKERS, fn (SttProviderKey $candidate): bool => $candidate !== $first && $this->router->configured($candidate)));
    }

    /**
     * The lines to hear again: the first [MAX_LINES] unsure ones in time order.
     *
     * @param  array<int, array<string, mixed>>  $segments
     * @return list<int>
     */
    public static function linesToCheck(array $segments): array
    {
        return array_slice(self::unsureLines($segments), 0, self::MAX_LINES);
    }

    /**
     * All lines the engine was not sure of: marked uncertain, or with a word below the confidence threshold; never an empty, a
     * flagged or a very short line.
     *
     * @param  array<int, array<string, mixed>>  $segments
     * @return list<int>
     */
    private static function unsureLines(array $segments): array
    {
        $out = [];
        foreach ($segments as $i => $s) {
            if (trim((string) ($s['text'] ?? '')) === '' || isset($s['flag']) || ((int) ($s['end_ms'] ?? 0) - (int) ($s['start_ms'] ?? 0)) < self::MIN_LINE_MS) {
                continue;
            }
            $unsureWord = array_filter((array) ($s['words'] ?? []), fn ($w): bool => is_array($w) && Word::isUncertain($w['confidence'] ?? null)) !== [];
            if (($s['uncertain'] ?? false) === true || $unsureWord) {
                $out[] = (int) $i;
            }
        }

        return $out;
    }

    /** Whether two engines heard the same words, [$at] of them (case, punctuation and Urdu spelling variants aside). */
    public static function agrees(string $a, string $b, float $at = self::AGREE_AT): bool
    {
        $words = fn (string $t): array => array_values(array_filter(preg_split('/\s+/u', trim((string) preg_replace('/[\p{P}\p{S}]+/u', ' ', mb_strtolower(UrduText::fold($t))))) ?: []));
        $x = $words($a);
        $y = $words($b);
        $longest = max(count($x), count($y));
        if ($longest === 0) {
            return true;
        }

        return 1 - self::distance($x, $y) / $longest >= $at;
    }

    /**
     * Whether something that counts is different in what a second engine heard: a number, money, a day, a month, a time or a "not", as
     * the gates of Madad's facts compare the two. A name or another word is not. While Madad is shut nobody asks.
     *
     * @param  array<string, mixed>  $segment
     */
    public static function isInDoubt(array $segment, string $heard): bool
    {
        if (config('madad.open') !== true) {
            return false;
        }
        $line = new Line(ref: '', text: (string) $segment['text'], language: is_string($segment['language'] ?? null) ? $segment['language'] : null);

        // The check itself is paid by now: a mistake in here costs only this one reading.
        return (bool) rescue(static fn (): bool => KeyFacts::notHeardTwice($line->text, $heard, $line->lang()) !== [], false);
    }

    /**
     * The lines as everybody but Madad gets them, without what an engine wrote in Hindi letters (HindiLines).
     *
     * @param  array<int, mixed>  $segments
     * @return array<int, mixed>
     */
    public static function withoutSecondReading(array $segments): array
    {
        return array_map(static fn (mixed $segment): mixed => is_array($segment) ? array_diff_key($segment, [self::SECOND_READING => true, self::NOT_HEARD => true, 'raw_text' => true]) : $segment, $segments);
    }

    /**
     * Word-level edit distance.
     *
     * @param  list<string>  $x
     * @param  list<string>  $y
     */
    private static function distance(array $x, array $y): int
    {
        $previous = range(0, count($y));
        foreach ($x as $i => $wx) {
            $current = [$i + 1];
            foreach ($y as $j => $wy) {
                $current[] = min($previous[$j + 1] + 1, $current[$j] + 1, $previous[$j] + ($wx === $wy ? 0 : 1));
            }
            $previous = $current;
        }

        return $previous[count($y)];
    }

    /**
     * Hears the unsure lines again and stores the disagreements. Returns what it did (also kept in `meta.double_check` when it is
     * over). [$token]: goes on with the lines that a check before it had to leave, and with nothing else.
     *
     * @return array<string, mixed>
     */
    public function run(Transcript $transcript, ?string $token = null): array
    {
        if ($token === null && ! $this->wanted($transcript)) {
            return ['skipped' => 'nothing_to_check'];
        }
        [$transcript, $left] = $this->take($transcript, $token) ?? [$transcript, null];
        if ($left === null) {
            return ['skipped' => 'nothing_to_check'];
        }
        $engines = $this->checkersFor($transcript);
        $session = $transcript->captureSession;
        $skip = match (true) {
            $left['lines'] === [] && $left['asked'] === [] => null,
            $token !== null && ! $this->isOnFor($transcript) => 'turned_off',
            $engines === [] && $left['asked'] === [] => 'no_second_engine',
            ! $this->prep->available() => 'no_ffmpeg',
            AiOff::is(AiOff::TRANSCRIPTION) => 'turned_off',
            app(BudgetGuard::class)->limitReached() || app(PlanLimits::class)->minutesReached($session->workspace_id, $session->user_id) => 'limit_reached',
            default => null,
        };
        // At the limit no engine gets a line any more. What AssemblyAI was sent before is paid for, so its answers are still fetched.
        $isPaid = $skip === 'limit_reached' && $left['asked'] !== [];
        $notes = [];
        $wait = $skip === null || $isPaid ? $this->hear($transcript, $isPaid ? [] : $engines, $left, $notes, now()->format('YmdHis')) : null;

        return $this->keep($transcript, $left, $notes, $wait, $isPaid && $left['lines'] === [] ? null : $skip);
    }

    /**
     * Begins a check, or goes on with the one that [$token] names: from here on no other job has these lines, and one that dies
     * leaves them in doubt. Null when there is nothing to do: the recording is deleted or in the bin, its words are other ones by
     * now, or another job was here before.
     *
     * @return array{0: Transcript, 1: Left}|null
     */
    private function take(Transcript $transcript, ?string $token): ?array
    {
        return DB::transaction(function () use ($transcript, $token): ?array {
            $fresh = Transcript::query()->lockForUpdate()->find($transcript->id);
            if ($fresh === null || $fresh->captureSession()->first()?->trashed() !== false) {
                return null;
            }
            $meta = $fresh->meta ?? [];
            /** @var Left|null $left */
            $left = $meta[self::LEFT] ?? null;
            $isSame = $left !== null && $left['run'] === self::runOf($fresh) && $fresh->status === TranscriptStatus::Completed;
            $segments = $fresh->segments ?? [];
            if ($token === null) {
                $unsure = $isSame ? [] : self::unsureLines($segments);
                $lines = array_slice($unsure, 0, self::MAX_LINES);
                if ($lines === []) {
                    return null;
                }
                $left = ['run' => self::runOf($fresh), 'token' => null, 'first_at' => now()->getTimestamp(), 'rounds' => 0,
                    'lines' => array_combine($lines, array_map(static fn (int $i): string => self::textOf($segments[$i]), $lines)), 'asked' => [],
                    'of' => count($lines), 'beyond' => count($unsure) - count($lines), 'provider' => null, 'checked' => 0, 'disagreements' => 0, 'failed' => 0];
                // Also those behind the most lines of a call: nobody hears them again.
                foreach (config('madad.open') === true ? $unsure : [] as $i) {
                    $segments[$i][self::NOT_HEARD] = true;
                }
            } elseif ($left === null || $left['token'] !== $token) {
                return null;
            } elseif (! $isSame) {
                $fresh->forceFill(['meta' => array_diff_key($meta, [self::LEFT => true])])->save();

                return null;
            } else {
                // A line that a person corrected meanwhile is theirs: nobody has to hear it.
                $isAsHeard = static fn (string $text, int $i): bool => isset($segments[$i]) && self::textOf($segments[$i]) === $text;
                $lines = array_filter($left['lines'], $isAsHeard, ARRAY_FILTER_USE_BOTH);
                $asked = array_filter($left['asked'], static fn (array $clip, int $i): bool => $isAsHeard($clip['of'], $i), ARRAY_FILTER_USE_BOTH);
                $left = [...$left, 'token' => null, 'of' => $left['of'] - count($left['lines']) - count($left['asked']) + count($lines) + count($asked), 'lines' => $lines, 'asked' => $asked];
            }
            $fresh->forceFill(['segments' => $segments, 'meta' => [...array_diff_key($meta, ['double_check' => true]), self::LEFT => $left]])->save();

            return [$fresh, $left];
        });
    }

    /**
     * Has the lines that are left heard by the first engine that has room, now or soon; the job itself never waits for it. Returns the seconds after which the rest is to
     * be tried again; null when nothing is left to try.
     *
     * @param  list<SttProviderKey>  $engines
     * @param  Left  $left
     * @param  array<int, Note>  $notes
     * @param  string  $row  names what this job spends (UsageLedger::recordCheck)
     */
    private function hear(Transcript $transcript, array $engines, array &$left, array &$notes, string $row): ?int
    {
        $time = $this->collect($transcript, $left, $notes);
        $temps = [];
        $sides = null;
        $open = function () use ($transcript, &$sides, &$temps): array {
            return $sides ??= $this->sides($transcript->captureSession->recordings()->get()->keyBy(fn (Recording $r): string => $r->role->value)->all(), $temps);
        };
        try {
            $wait = null;
            foreach ($left['lines'] === [] ? [] : $engines as $engine) {
                $wait = $this->hearBy($engine, $transcript, $left, $notes, $row, $open, $temps);
                if ($wait === null || self::mayWait($left, $wait)) {
                    break;
                }
            }
            if ($wait !== null && ! self::mayWait($left, $wait)) {
                $wait = $this->mayAsk($transcript, $left) ? $this->ask($transcript, $left, $row, $open, $temps, $time) : null;
            }
            $wait = $left['asked'] === [] ? $wait : min($wait ?? self::ASK_SECONDS, self::ASK_SECONDS);

            return $wait !== null && self::mayWait($left, $wait) ? $wait : null;
        } finally {
            foreach ($temps as $temp) {
                @unlink($temp);
            }
        }
    }

    /**
     * Whether AssemblyAI may take the lines that nobody else has room for: a setting that is off (AssemblyAiClips), for words that
     * Soniox wrote, and only while there is time for its answer.
     *
     * @param  Left  $left
     */
    private function mayAsk(Transcript $transcript, array $left): bool
    {
        return $transcript->providerKey() === SttProviderKey::Soniox && $this->clips->isOn() && self::mayWait($left, self::ASK_SECONDS);
    }

    /**
     * Sends the lines that are left to AssemblyAI, which answers later: collect() asks for it, in another job. Each line that is sent is billed as a row of its own.
     *
     * @param  Left  $left
     * @param  Closure(): array<int, string>  $open
     * @param  list<string>  $temps
     * @param  float  $time  the seconds that this job still has for it (collect())
     * @return int|null the seconds after which it has room for those that are left, or another job has time for them
     */
    private function ask(Transcript $transcript, array &$left, string $row, Closure $open, array &$temps, float $time): ?int
    {
        foreach ($left['lines'] as $i => $text) {
            if ($time < AssemblyAiClips::SEND_SECONDS) {
                return self::ASK_SECONDS; // also before the sound is opened: that takes long
            }
            $sides = $open();
            $began = now();
            try {
                $clip = $this->clipOf($transcript, $i, $sides, $temps);
                if ($clip === null) {
                    return null;
                }
                $until = now()->getTimestamp() + AssemblyAiClips::ANSWER_SECONDS; // from before it was sent: never later than its deletion
                $left['asked'][$i] = ['of' => $text, 'job' => $this->clips->send($transcript, $clip[0], (int) round($clip[1] * 1000), $row.'/'.$i, $time), 'until' => $until];
            } catch (Throwable $e) {
                $wait = self::noRoom($e);
                if ($wait !== null) {
                    return $wait;
                }
                self::lost($transcript, SttProviderKey::AssemblyAi, $i, $left, $e);
                $left['lost'] = ($left['lost'] ?? 0) + 1;
                if ($left['lost'] >= 2) {
                    return null; // also when the first one was lost in an earlier job: a slow company may leave time for only one in each
                }

                continue;
            } finally {
                $time -= $began->diffInSeconds(now(), true);
            }
            unset($left['lines'][$i]);
        }

        return null;
    }

    /**
     * The answers to what ask() sent, as far as they are there. After the second question that AssemblyAI could not answer (none in time, or
     * an error of its own) this job asks no more, and after the first one it sends nothing: a line sent to a company that is away is lost.
     *
     * @param  Left  $left
     * @param  array<int, Note>  $notes
     * @return float the seconds that this job still has for sending
     */
    private function collect(Transcript $transcript, array &$left, array &$notes): float
    {
        $time = (float) self::HOLD_SECONDS;
        $unanswered = 0;
        foreach ($left['asked'] as $i => $clip) {
            if (now()->getTimestamp() >= $clip['until']) {
                unset($left['asked'][$i]);
                self::names(SttProviderKey::AssemblyAi, $left);
                $left['failed']++;

                continue;
            }
            if ($unanswered >= 2 || $time < AssemblyAiClips::REQUEST_SECONDS) {
                continue; // the next job begins with it
            }
            unset($left['asked'][$i]);
            $began = now();
            try {
                $text = $this->clips->answer($clip['job'], $time);
            } catch (Throwable $e) {
                if ($e instanceof ConnectionException || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429))) {
                    $left['asked'][$i] = $clip; // it is paid, and may be there the next time, after those that nobody has asked for yet
                    $unanswered++;

                    continue;
                }
                self::lost($transcript, SttProviderKey::AssemblyAi, $i, $left, $e);

                continue;
            } finally {
                $time -= $began->diffInSeconds(now(), true);
            }
            if ($text === null) {
                $left['asked'][$i] = $clip;
            } else {
                self::heard($transcript, SttProviderKey::AssemblyAi, $i, $text, $left, $notes);
            }
        }

        return $unanswered === 0 ? $time : 0.0;
    }

    /**
     * One engine hears the lines, one after the other; what it costs is one row, which grows with each answer. Returns the seconds after
     * which it has room again for those it has left; null when it is through with them, or two clips failed.
     *
     * @param  Left  $left
     * @param  array<int, Note>  $notes
     * @param  Closure(): array<int, string>  $open
     * @param  list<string>  $temps
     */
    private function hearBy(SttProviderKey $engine, Transcript $transcript, array &$left, array &$notes, string $row, Closure $open, array &$temps): ?int
    {
        $driver = $this->stt->driver($engine);
        $wait = $driver instanceof ClipTranscriber ? $this->waitFor($engine) : 0;
        if (! $driver instanceof ClipTranscriber || $wait > 0) {
            return $wait; // before the sound is opened: that takes long, and is for nothing when the day is full
        }
        $sides = $open();
        $failed = $billedMs = 0;
        foreach (array_keys($left['lines']) as $i) {
            try {
                $clip = $this->clipOf($transcript, $i, $sides, $temps);
                if ($clip === null) {
                    return null;
                }
                $answer = $driver->transcribeClip($clip[0], $clip[1], $transcript->language);
            } catch (Throwable $e) {
                $wait = self::noRoom($e);
                if ($wait !== null) {
                    return $wait;
                }
                self::lost($transcript, $engine, $i, $left, $e);
                if (++$failed >= 2) {
                    return null; // a key or quota problem: stop instead of failing every line
                }

                continue;
            }
            unset($left['lines'][$i]);
            $billedMs += $answer['billed_ms'];
            $this->ledger->noteCheck($transcript, $engine, $billedMs, $row);
            self::heard($transcript, $engine, $i, $answer['text'], $left, $notes);
        }

        return null;
    }

    /**
     * The line [$i], cut out of its speaker's sound.
     *
     * @param  array<int, string>  $sides
     * @param  list<string>  $temps
     * @return array{0: string, 1: float}|null its file and its seconds; null when there is no sound
     */
    private function clipOf(Transcript $transcript, int $i, array $sides, array &$temps): ?array
    {
        $s = $transcript->segments[$i];
        $wav = $sides[(int) ($s['channel'] ?? 1) === 2 ? 2 : 1] ?? $sides[1] ?? null;
        if ($wav === null) {
            return null;
        }
        $start = max(0.0, (int) $s['start_ms'] / 1000 - self::PAD_S);
        $end = min($start + self::MAX_CLIP_S, (int) $s['end_ms'] / 1000 + self::PAD_S);
        $clip = $temps[] = $this->uploads->tempPath('check-'.$i).'.flac';

        return [$this->prep->cut($wav, $start, $end, $clip), $end - $start];
    }

    /**
     * A clip that got no answer: it may be billed, so it is not sent again. What the engine wrote about it stays out of the log: it can
     * hold the words of the call, or the address of its sound.
     *
     * @param  Left  $left
     */
    private static function lost(Transcript $transcript, SttProviderKey $engine, int $i, array &$left, Throwable $e): void
    {
        unset($left['lines'][$i]);
        self::names($engine, $left);
        $left['failed']++;
        Log::warning('Double-check clip failed', ['transcript' => $transcript->id, 'provider' => $engine->value, 'error' => ProviderCopyEraser::reason($e)]);
    }

    /**
     * The check names the engine that heard its first line, and until one did the last that lost a line. An engine that nobody sent a line
     * to is never named.
     *
     * @param  Left  $left
     */
    private static function names(SttProviderKey $engine, array &$left): void
    {
        $left['provider'] = $left['checked'] === 0 ? $engine->value : $left['provider'];
    }

    /**
     * @param  Left  $left
     * @param  array<int, Note>  $notes
     */
    private static function heard(Transcript $transcript, SttProviderKey $engine, int $i, string $text, array &$left, array &$notes): void
    {
        self::names($engine, $left);
        $left['checked']++;
        // An engine that heard nothing at all in a line has not heard what the first one wrote: it stays in doubt.
        if ($text !== '') {
            $notes[$i] = self::note($transcript->segments[$i], $text, $engine);
            $left['disagreements'] += (int) ($notes[$i]['key'] === 'check');
        }
    }

    /**
     * What a line gets for what [$engine] heard in it.
     *
     * @param  array<string, mixed>  $segment
     * @return Note
     */
    private static function note(array $segment, string $heard, SttProviderKey $engine): array
    {
        // Of what it wrote in Hindi letters we know the sound alone. Then nearly the same is not enough: each other word is shown.
        $isHindi = HindiLetters::inWords($heard);
        $heard = HindiLetters::inUrdu($heard);
        $mended = RiyalWords::asMended($heard, [$segment]);

        $isSame = ! $isHindi && self::isSameLine($segment, $mended);

        return ['of' => self::textOf($segment), 'isHeard' => $isSame && isset($segment[self::NOT_HEARD]), ...match (true) {
            ! self::agrees((string) $segment['text'], $mended, $isHindi ? 1.0 : self::AGREE_AT) => ['key' => 'check', 'value' => ['provider' => $engine->value, 'label' => $engine->getLabel(), 'text' => $heard]],
            // Also when the line stays in doubt for another word alone ("Ahmed", "Hamad"): what was heard there says why.
            (config('madad.open') === true && ! $isSame) || self::isInDoubt($segment, $mended) => ['key' => self::SECOND_READING, 'value' => ['provider' => $engine->value, 'text' => $heard]],
            default => ['key' => null, 'value' => []],
        }];
    }

    /**
     * Whether what a second engine heard is this line: nothing else takes the doubt away from a line that waits for it.
     *
     * @param  array<string, mixed>  $segment
     */
    private static function isSameLine(array $segment, string $heard): bool
    {
        $language = is_string($segment['language'] ?? null) ? $segment['language'] : null;

        return (bool) rescue(static fn (): bool => SameLine::canBe((string) $segment['text'], $heard, $language), false);
    }

    /**
     * [$segment] with what [$engine] heard in its place ([$heard]) while other words stood there (TranscriptEditor::withKnown): compared
     * like any line, and nobody is asked again.
     *
     * @param  array<string, mixed>  $segment
     * @return array<string, mixed>
     */
    public static function compared(array $segment, string $heard, SttProviderKey $engine): array
    {
        $note = self::note($segment, $heard, $engine);

        return $note['key'] === null ? $segment : [...$segment, $note['key'] => $note['value']];
    }

    /**
     * Saves what was heard, and either queues the check again for what is left ([$wait] seconds from now) or ends it.
     *
     * @param  Left  $left
     * @param  array<int, Note>  $notes
     * @return array<string, mixed>
     */
    private function keep(Transcript $transcript, array $left, array $notes, ?int $wait, ?string $skip): array
    {
        $isWhole = $left['checked'] === $left['of'];
        $summary = $skip !== null && $left['rounds'] === 0 ? ['skipped' => $skip] : ['provider' => $left['provider'], 'checked' => $left['checked'], ...($isWhole ? [] : ['of' => $left['of']]), ...($left['beyond'] === 0 ? [] : ['beyond' => $left['beyond']]),
            'disagreements' => $left['disagreements'], 'failed' => $left['failed'], ...($skip === null ? [] : ['skipped' => $skip])];
        $summary['at'] = now()->toAtomString();
        if ($wait !== null) {
            $left = [...$left, 'token' => (string) Str::ulid(), 'rounds' => $left['rounds'] + 1];
        }
        $isKept = DB::transaction(function () use ($transcript, $left, $notes, $summary, $wait): bool {
            $fresh = Transcript::query()->lockForUpdate()->find($transcript->id);
            if ($fresh === null || self::runOf($fresh) !== $left['run']) {
                return false; // deleted or transcribed anew meanwhile
            }
            $segments = $fresh->segments ?? [];
            foreach ($notes as $i => $note) {
                // A line edited meanwhile keeps the user's words and gets no note.
                if (! isset($segments[$i]) || self::textOf($segments[$i]) !== $note['of']) {
                    continue;
                }
                if ($note['isHeard']) {
                    unset($segments[$i][self::NOT_HEARD]);
                }
                if ($note['key'] === 'check') {
                    unset($segments[$i][self::SECOND_READING]);
                }
                // What people see beside the line (`check`) is never touched by a second reading.
                $segments[$i] = $note['key'] === null ? $segments[$i] : [...$segments[$i], $note['key'] => $note['value']];
            }
            $meta = array_diff_key($fresh->meta ?? [], [self::LEFT => true]);
            $fresh->forceFill(['segments' => $segments, 'meta' => $wait === null ? [...$meta, 'double_check' => $summary] : [...$meta, self::LEFT => $left]])->save();

            return true;
        });
        if ($isKept && $wait !== null) {
            DoubleCheckJob::dispatch($transcript->id, $left['token'])->delay(now()->addSeconds($wait));
        }

        return $summary;
    }

    /** One run of an engine: a transcript that is made anew is another one, in the same row. */
    private static function runOf(Transcript $transcript): string
    {
        return $transcript->provider.'@'.($transcript->completed_at?->getTimestamp() ?? 0);
    }

    /** @param  array<string, mixed>  $segment */
    private static function textOf(array $segment): string
    {
        return sha1((string) ($segment['text'] ?? ''));
    }

    /** @param  Left  $left */
    private static function mayWait(array $left, int $seconds): bool
    {
        return $left['rounds'] < self::MAX_ROUNDS && now()->getTimestamp() + $seconds <= $left['first_at'] + self::WAIT_MINUTES * 60;
    }

    /** Seconds until [$engine] has room for one clip, as far as we count it ourselves: Groq's. The others say it when they are asked. */
    private function waitFor(SttProviderKey $engine): int
    {
        $key = $engine === SttProviderKey::Groq ? $this->vault->get('groq', 'api_key') : null;

        return $key === null ? 0 : self::atLeast($this->pacer->waitFor(GroqPacer::keyId($key), GroqWhisperDriver::MIN_BILLED_MS));
    }

    /** The seconds to wait when [$e] says that the engine has no room now (its rate limits); null for a real failure. */
    private static function noRoom(Throwable $e): ?int
    {
        return match (true) {
            $e instanceof ProviderBusy => self::atLeast(max(1, $e->retryAfterSeconds)),
            $e instanceof RequestException && $e->response->status() === 429 => self::atLeast(max(1, EngineWait::retryAfter($e->response) ?? self::BUSY_SECONDS)),
            default => null,
        };
    }

    /** No wait stays none; a short one is as long as any wait for an engine. */
    private static function atLeast(int $seconds): int
    {
        return $seconds <= 0 ? 0 : max(EngineWait::MIN_SECONDS, $seconds);
    }

    /**
     * Each speaker's audio as 16 kHz mono: the per-channel files when the device sent them, else each channel of a
     * stereo file, else the one mono file.
     *
     * @param  array<string, Recording>  $recordings
     * @param  list<string>  $temps
     * @return array<int, string>
     */
    public function sides(array $recordings, array &$temps): array
    {
        $out = [];
        $one = $recordings[RecordingRole::Channel1->value] ?? null;
        $two = $recordings[RecordingRole::Channel2->value] ?? null;
        if ($one?->isReady() && $two?->isReady()) {
            foreach ([1 => $one, 2 => $two] as $channel => $recording) {
                $plain = $temps[] = $this->uploads->decryptToTemp($recording);
                $out[$channel] = $this->prep->extractChannel($plain, null, $temps[] = $this->uploads->tempPath('check-side-'.$channel).'.wav');
            }

            return $out;
        }
        $primary = $recordings[RecordingRole::Primary->value] ?? null;
        if (! $primary instanceof Recording || ! $primary->isReady()) {
            return [];
        }
        $plain = $temps[] = $this->uploads->decryptToTemp($primary);
        if ((int) ($primary->channels ?? 1) === 2) {
            foreach ([1, 2] as $channel) {
                $out[$channel] = $this->prep->extractChannel($plain, $channel, $temps[] = $this->uploads->tempPath('check-side-'.$channel).'.wav');
            }

            return $out;
        }

        return [1 => $this->prep->extractChannel($plain, null, $temps[] = $this->uploads->tempPath('check-side-1').'.wav')];
    }
}

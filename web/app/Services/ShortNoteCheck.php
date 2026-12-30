<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\ShortNoteCheckJob;
use App\Models\Recording;
use App\Models\Transcript;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Usage\AiOff;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Audio\AudioPrep;
use App\Stt\Contracts\ClipTranscriber;
use App\Stt\Data\Word;
use App\Stt\Exceptions\ProviderBusy;
use App\Stt\LanguageRouter;
use App\Stt\SttManager;
use App\Stt\WordAlign;
use App\Support\HindiLetters;
use Closure;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Double-check short notes (since v1.5, Phase 1C; Settings → Recording, on by default): a recording of at most
 * [MAX_MS] is heard by a second engine too, the cheapest other one that knows the language, and the two are lined up
 * word by word. Where they agree the text is plain; where they differ the word is marked unsure and keeps the other
 * engine's version (`alt`), so every app shows both on a tap. Only when they differ, a third engine breaks the tie
 * (tieBreakerFor): two engines against one say which word it "probably" is. The text itself always stays the first
 * engine's: nothing is replaced by a guess.
 *
 * Every engine run is billed as its own usage row, so Usage shows what the check costs per note and per language.
 *
 * What could not be checked is not sure: each line the first engine was not sure of is in doubt for Madad from the moment its
 * words are stored ([begin], DoubleCheck::NOT_HEARD, which nobody else sees) until a second engine has heard its side. So it stays
 * in doubt whenever the check ends without an answer, also when its job dies or never begins. An engine without room (Groq's
 * limits) is asked again for the sides that are left, never later than DoubleCheck::WAIT_MINUTES after the first try; the job
 * itself never waits for it. While Madad is shut (`madad.open`) nothing of this happens.
 *
 * @phpstan-type Stats array{words: int, disputed: int, probably: int, kept: int, unreliable: list<int>}
 * @phpstan-type Left array{run: string, token: string|null, first_at: int, rounds: int, lines: array<int, string>, sides: list<int>, spoke: list<int>, provider: string|null, reused: bool, tie_breaker: string|null, stats: Stats, cost: float}
 */
final class ShortNoteCheck
{
    public const SETTING = 'accuracy.double_check_short';

    /** Recordings up to 3 minutes. */
    public const MAX_MS = 180_000;

    /** Engines asked first to break a tie, and only for that (they cost more): never the second engine. */
    public const TIE_BREAKERS = [SttProviderKey::Gemini, SttProviderKey::ElevenLabs];

    /** Below this share of matching words the second engine heard something else (a wrong language): nothing is marked. */
    public const MIN_AGREEMENT = 0.3;

    /** The confidence an unsure word gets, so every app's existing unsure style shows it. */
    public const UNSURE_CONFIDENCE = 0.2;

    /**
     * The key in `meta` for a check that is not over: what was done so far, the sides that are left, and a hash of each line's text
     * (never its words). `token` names the job that goes on with it, and is null while one is at work.
     */
    public const LEFT = 'short_check_left';

    /** `meta.views` of views that were made before a word was marked: they fit no text any more (TranscriptViews::storedStatus). */
    public const OLD_VIEWS = ['fingerprint' => ''];

    /** So many words from its border a word that only the second engine heard can still belong to a line: "twenty, um, | five thousand". */
    private const BORDER = 3;

    /** The `token` of a check whose first job has not begun. */
    private const FIRST = 'first';

    /** On a line while it is compared, never saved: the second engine wrote words of it in Hindi letters. */
    private const HINDI = 'hindi';

    /** So often one check is queued again at most: a queue that knows no delay would go on without an end. */
    private const MAX_ROUNDS = 60;

    /** An engine that refuses for its limits and does not say for how long is asked again after so many seconds. */
    private const BUSY_SECONDS = 60;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly SttManager $stt,
        private readonly LanguageRouter $router,
        private readonly AudioPrep $prep,
        private readonly UsageLedger $ledger,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get(self::SETTING, true);
    }

    /** How long the recording is: its files' length, else where its last line ends. */
    public static function lengthMs(Transcript $transcript): int
    {
        $session = $transcript->captureSession;
        $fromFiles = (int) ($session->duration_ms ?? 0);
        if ($fromFiles <= 0) {
            $fromFiles = (int) $session->recordings()->max('duration_ms');
        }
        $fromLines = (int) collect($transcript->segments ?? [])->max(fn (array $s): int => (int) ($s['end_ms'] ?? 0));

        return $fromFiles > 0 ? $fromFiles : $fromLines;
    }

    public function wanted(Transcript $transcript): bool
    {
        return $this->enabled() && self::isToCheck($transcript) && DoubleCheck::entitled($transcript);
    }

    private static function isToCheck(Transcript $transcript): bool
    {
        // The final transcript only: the second version a wild disagreement starts is not checked again.
        return $transcript->kind === TranscriptKind::Final
            && $transcript->status === TranscriptStatus::Completed
            && ! isset(($transcript->meta ?? [])['short_check'])
            && trim((string) $transcript->text) !== ''
            && self::lengthMs($transcript) <= self::MAX_MS;
    }

    /**
     * Engines that can hear a clip in [$language] here, cheapest first (console price table), without [$except].
     *
     * @param  list<SttProviderKey>  $except
     * @return list<SttProviderKey>
     */
    public function cheapest(?string $language, array $except): array
    {
        $out = [];
        foreach ($this->router->candidates($language) as $engine) {
            if (! in_array($engine, $except, true) && $this->stt->driver($engine) instanceof ClipTranscriber) {
                $out[] = $engine;
            }
        }
        usort($out, fn (SttProviderKey $a, SttProviderKey $b): int => $this->settings->orderPrice($a, SttUseCase::VoiceNote) <=> $this->settings->orderPrice($b, SttUseCase::VoiceNote));

        return $out;
    }

    /** The second engine: the cheapest other one that is not a tie-breaker. */
    public function checkerFor(Transcript $transcript): ?SttProviderKey
    {
        return $this->checkersFor($transcript)[0] ?? null;
    }

    /** @return list<SttProviderKey> all that may be the second engine, the cheapest first */
    private function checkersFor(Transcript $transcript): array
    {
        return $this->cheapest($transcript->language, array_values(array_filter([$transcript->providerKey(), ...self::TIE_BREAKERS])));
    }

    /** The tie-breaker, never one of the two already heard: the cheapest of TIE_BREAKERS that may hear it here, else the next engine. */
    public function tieBreakerFor(Transcript $transcript, ?SttProviderKey $checker): ?SttProviderKey
    {
        $first = $transcript->providerKey();
        $left = $this->cheapest($transcript->language, array_values(array_filter([$first, $checker])));

        return array_values(array_filter($left, fn (SttProviderKey $e): bool => in_array($e, self::TIE_BREAKERS, true)))[0] ?? $left[0] ?? null;
    }

    /**
     * The words were stored just now, and the job that checks them is queued next: from here on its unsure lines are in doubt,
     * and a line that a person corrects before the job begins is theirs.
     */
    public function begin(Transcript $transcript): void
    {
        if (config('madad.open') !== true) {
            return;
        }
        DB::transaction(function () use ($transcript): void {
            $fresh = Transcript::query()->lockForUpdate()->find($transcript->id);
            if ($fresh !== null && ($fresh->meta[self::LEFT]['run'] ?? null) !== self::runOf($fresh) && self::isToCheck($fresh)) {
                [$segments, $left] = self::opened($fresh);
                $fresh->forceFill(['segments' => $segments, 'meta' => [...($fresh->meta ?? []), self::LEFT => $left]])->save();
            }
        });
        $transcript->refresh();
    }

    /** @return array{0: array<int, array<string, mixed>>, 1: Left} the lines with their marks, and a check in which nothing is done yet */
    private static function opened(Transcript $transcript): array
    {
        $segments = $transcript->segments ?? [];
        $left = ['run' => self::runOf($transcript), 'token' => self::FIRST, 'first_at' => now()->getTimestamp(), 'rounds' => 0, 'lines' => array_map(self::textOf(...), $segments),
            'sides' => array_values(array_unique(array_map(self::sideOf(...), $segments))), 'spoke' => [], 'provider' => null, 'reused' => false, 'tie_breaker' => null,
            'stats' => ['words' => 0, 'disputed' => 0, 'probably' => 0, 'kept' => 0, 'unreliable' => []], 'cost' => 0.0];
        foreach (config('madad.open') === true ? $segments : [] as $i => $line) {
            if (self::isUnsure($line)) {
                $segments[$i][DoubleCheck::NOT_HEARD] = true;
            }
        }

        return [$segments, $left];
    }

    /**
     * Hears the note again and marks the words the engines disagree on. Returns the summary (kept in `meta.short_check` when it is
     * over). [$token]: goes on with the sides that a check before it had to leave, and with nothing else.
     *
     * @return array<string, mixed>
     */
    public function run(Transcript $transcript, ?string $token = null): array
    {
        if (config('madad.open') !== true && $token === null && ! $this->wanted($transcript)) {
            return ['skipped' => 'not_wanted']; // as it always was: a check that was switched off since it was queued leaves no trace
        }
        [$transcript, $left] = $this->take($transcript, $token) ?? [$transcript, null];
        if ($left === null) {
            return ['skipped' => 'not_wanted'];
        }
        $session = $transcript->captureSession;
        $engines = $this->checkersFor($transcript);
        // A note first heard by another engine (Auto, then its language's own engine) already has a second opinion.
        $firstRun = ($transcript->meta ?? [])['first_run'] ?? null;
        $reuse = is_array($firstRun) && is_array($firstRun['channels'] ?? null) && ($firstRun['provider'] ?? null) !== $transcript->provider;
        $checker = $reuse ? SttProviderKey::tryFrom((string) $firstRun['provider']) ?? $engines[0] ?? null : $engines[0] ?? null;
        $why = match (true) {
            ! $this->enabled() || ! DoubleCheck::entitled($transcript) => 'turned_off', // since it was queued
            $checker === null => 'no_second_engine',
            ! $reuse && ! $this->prep->available() => 'no_ffmpeg',
            app(BudgetGuard::class)->limitReached() || app(PlanLimits::class)->minutesReached($session->workspace_id, $session->user_id) => 'limit_reached',
            AiOff::is(AiOff::TRANSCRIPTION) => 'turned_off',
            default => null,
        };
        if ($checker === null || $why !== null) {
            return $this->keep($transcript, $left, [], [], [], null, $why, null);
        }

        $left['reused'] = $reuse;
        $taken = $left;
        $segments = $transcript->segments ?? [];
        $temps = [];
        $billed = [];
        $heard = [];
        $wait = null;
        try {
            $sides = null;
            $sideOf = function (int $channel) use (&$sides, &$temps, $session): ?string {
                $sides ??= app(DoubleCheck::class)->sides($session->recordings()->get()->keyBy(fn (Recording $r): string => $r->role->value)->all(), $temps);

                return $sides[$channel] ?? $sides[1] ?? null;
            };
            if ($reuse) {
                foreach ($left['sides'] as $channel) {
                    $heard[$channel] = [$checker, (string) ($firstRun['channels'][(string) $channel] ?? $firstRun['channels'][$channel] ?? '')];
                }
            } else {
                [$wait, $why] = $this->hearSides($engines, $transcript, $left, $sideOf, $heard, $billed);
            }
            $segments = $this->compareAll($segments, $heard, $transcript, $left, $sideOf, $billed);
        } catch (Throwable $e) {
            // Nothing of a comparison that broke is saved: these sides were not heard again.
            Log::warning('Short-note check failed', ['transcript' => $transcript->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            [$left, $heard, $wait, $why] = [$taken, [], null, 'failed'];
        } finally {
            foreach ($temps as $temp) {
                @unlink($temp);
            }
        }

        return $this->keep($transcript, $left, $segments, $heard, $billed, $wait, $why, $checker);
    }

    /**
     * Begins a check, or goes on with the one that [$token] names: from here on no other job has these sides, and the unsure lines
     * are in doubt. Null when there is nothing to do: not a short finished recording, checked already, deleted or in the bin, other
     * words by now, or another job was here before.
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
            $isSame = $left !== null && $left['run'] === self::runOf($fresh) && $fresh->status === TranscriptStatus::Completed && $fresh->kind === TranscriptKind::Final;
            $segments = $fresh->segments ?? [];
            if ($token === null) {
                if (($isSame && $left['token'] !== self::FIRST) || ! self::isToCheck($fresh)) {
                    return null;
                }
                [$segments, $left] = $isSame ? [$segments, $left] : self::opened($fresh);
                $left = [...$left, 'token' => null, 'first_at' => now()->getTimestamp()];
            } elseif ($left === null || $left['token'] !== $token) {
                return null;
            } elseif (! $isSame) {
                $fresh->forceFill(['meta' => array_diff_key($meta, [self::LEFT => true])])->save();

                return null;
            } else {
                $left['token'] = null;
            }
            $fresh->forceFill(['segments' => $segments, 'meta' => [...$meta, self::LEFT => $left]])->save();

            return [$fresh, $left];
        });
    }

    /**
     * Has the sides that are left heard by the first engine that has room, now or soon. What was heard stands in [$heard].
     *
     * @param  list<SttProviderKey>  $engines
     * @param  Left  $left
     * @param  Closure(int): (string|null)  $sideOf
     * @param  array<int, array{0: SttProviderKey, 1: string|null}>  $heard
     * @param  array<string, int>  $billed
     * @return array{0: int|null, 1: string|null} the seconds after which the rest is to be tried again, and why there is a rest
     */
    private function hearSides(array $engines, Transcript $transcript, array $left, Closure $sideOf, array &$heard, array &$billed): array
    {
        foreach ($engines as $engine) {
            try {
                foreach (array_diff($left['sides'], array_keys($heard)) as $channel) {
                    $heard[$channel] = [$engine, $this->hear($engine, $sideOf($channel), $transcript, $billed)];
                }

                return [null, null];
            } catch (Throwable $e) {
                $wait = config('madad.open') === true ? self::noRoom($e) : null;
                if ($wait === null) {
                    // It may be billed, so it is not sent again.
                    Log::warning('Short-note check failed', ['transcript' => $transcript->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                    if (config('madad.open') !== true) {
                        [$heard, $billed] = [[], []]; // as it always was: one side that got no answer ends the whole check
                    }

                    return [null, 'failed'];
                }
                if ($left['rounds'] < self::MAX_ROUNDS && now()->getTimestamp() + $wait <= $left['first_at'] + DoubleCheck::WAIT_MINUTES * 60) {
                    return [$wait, 'no_room'];
                }
            }
        }

        return [null, 'no_room'];
    }

    /**
     * Marks the words of all sides that were heard. While Madad is shut a third engine that fails for one side breaks no tie at all,
     * as it always was.
     *
     * @param  array<int, array<string, mixed>>  $segments
     * @param  array<int, array{0: SttProviderKey, 1: string|null}>  $heard
     * @param  Left  $left
     * @param  Closure(int): (string|null)  $sideOf
     * @param  array<string, int>  $billed
     * @return array<int, array<string, mixed>>
     */
    private function compareAll(array $segments, array $heard, Transcript $transcript, array &$left, Closure $sideOf, array &$billed, bool $hasThird = true): array
    {
        [$marked, $taken] = [$segments, $left];
        foreach ($heard as $channel => [$engine, $text]) {
            $marked = $this->compare($marked, $channel, $engine, (string) $text, $transcript, $left, $sideOf, $billed, $hasThird);
            if ($marked === null) {
                $left = $taken;

                return $this->compareAll($segments, $heard, $transcript, $left, $sideOf, $billed, false);
            }
        }

        return $marked;
    }

    /**
     * Marks the words of one side that [$engine] heard otherwise ([$wrote], in Urdu letters where it wrote Hindi ones); a third engine
     * breaks the tie, but not with a word in Hindi letters. Null when that one failed and no other side may keep its answer either.
     *
     * @param  array<int, array<string, mixed>>  $segments
     * @param  Left  $left
     * @param  Closure(int): (string|null)  $sideOf
     * @param  array<string, int>  $billed
     * @return array<int, array<string, mixed>>|null
     */
    private function compare(array $segments, int $channel, SttProviderKey $engine, string $wrote, Transcript $transcript, array &$left, Closure $sideOf, array &$billed, bool $hasThird): ?array
    {
        $text = HindiLetters::inUrdu($wrote);
        $left['provider'] ??= $engine->value;
        $marked = self::mark($segments, [$channel => $text], $engine);
        $tie = $hasThird && $marked['stats']['disputed'] > 0 ? $this->tieBreakerFor($transcript, $engine) : null;
        if ($tie !== null) {
            try {
                $marked = self::mark($segments, [$channel => $text], $engine, [$channel => (string) $this->hear($tie, $sideOf($channel), $transcript, $billed)], $tie);
                $left['tie_breaker'] = $tie->value;
            } catch (Throwable $e) {
                // Nobody broke the tie: what the two engines heard stays, both versions of it.
                Log::warning('Short-note tie-breaker failed', ['transcript' => $transcript->id, 'engine' => $tie->value, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                if (config('madad.open') !== true) {
                    return null;
                }
            }
        }
        foreach (['words', 'disputed', 'probably', 'kept'] as $count) {
            $left['stats'][$count] += $marked['stats'][$count];
        }
        $left['stats']['unreliable'] = [...$left['stats']['unreliable'], ...$marked['stats']['unreliable']];
        if (trim($text) !== '') {
            $left['spoke'][] = $channel;
        }

        $lineOf = $marked['lines'][$channel] ?? [];
        $segments = self::withSecondReadings($marked['segments'], $channel, $text, $lineOf, $engine);
        foreach (self::inHindi($wrote, $text, $lineOf) as $i) {
            $segments[$i][self::HINDI] = true;
        }

        return $segments;
    }

    /**
     * The lines of which the second engine wrote a word or a number in Hindi letters.
     *
     * @param  array<int, int>  $lineOf  the line of each word of [$text], see [mark]
     * @return list<int>
     */
    private static function inHindi(string $wrote, string $text, array $lineOf): array
    {
        $words = WordAlign::tokens($wrote);
        // A lone sign without a sound is no word any more in Urdu letters. Then nobody knows which line it was in.
        $isSame = count($words) === count(WordAlign::tokens($text));

        return array_values(array_unique(array_filter($lineOf, static fn (int $word): bool => HindiLetters::inWords($isSame ? $words[$word] : $wrote), ARRAY_FILTER_USE_KEY)));
    }

    /**
     * Words that count as the same can still be another number or other money: "1.5" and "15", "$500" and "€500" are one word to
     * WordAlign. And a word that only the second engine heard between two lines can belong to either: "the price. | Five thousand" and
     * "the price twenty five thousand". So the numbers, days and nots of the whole side are compared as one text, and each line with a
     * doubt in it keeps what the second engine heard there for Madad (DoubleCheck::SECOND_READING); its gates compare the two.
     *
     * @param  array<int, array<string, mixed>>  $segments
     * @param  array<int, int>  $lineOf  the line of each word of [$text], see [mark]
     * @return array<int, array<string, mixed>>
     */
    private static function withSecondReadings(array $segments, int $channel, string $text, array $lineOf, SttProviderKey $engine): array
    {
        if (config('madad.open') !== true || $lineOf === []) {
            return $segments;
        }
        [$first, $places, $languages, $own] = ['', [], [], []];
        foreach ($segments as $i => $line) {
            $said = (string) ($line['text'] ?? '');
            if (self::sideOf($line) !== $channel || isset($line['flag']) || trim($said) === '') {
                continue;
            }
            $start = mb_strlen($first);
            $places[$i] = [$start, $start + mb_strlen($said)];
            $first .= $said.(preg_match('/[.!?؟۔]\s*$/u', $said) === 1 ? ' ' : '. '); // "photos are 20 | Seven thousand" is no 27,000
            $languages[$i] = (new Line(ref: '', text: $said, language: is_string($line['language'] ?? null) ? $line['language'] : null))->lang();
        }
        foreach ($lineOf as $word => $i) {
            $own[$i] = [min($word, $own[$i][0] ?? $word), max($word, $own[$i][1] ?? $word)];
        }
        $heard = self::withSigns($text);
        $asMended = self::withSigns(RiyalWords::asMended($text, $segments));
        $second = '';
        $starts = [];
        foreach (count($asMended) === count($heard) ? $asMended : $heard as $word) {
            $starts[] = mb_strlen($second);
            $second .= $word.' ';
        }
        $wordAt = static fn (int $place): int => max(0, count(array_filter($starts, static fn (int $start): bool => $start <= $place)) - 1);
        // Whether a line of another language says the same in its own: a number that only that language knows ("بیس" beside "20") is no news.
        $isSame = static fn (int $i): bool => $own[$i][1] - $own[$i][0] < count(WordAlign::tokens((string) $segments[$i]['text']))
            && KeyFacts::notHeardTwice((string) $segments[$i]['text'], implode(' ', array_slice($heard, $own[$i][0], $own[$i][1] - $own[$i][0] + 1)), $languages[$i]) === [];
        $readings = self::turnedAtBorders($first, $second, $places, $languages, $own, $wordAt);
        foreach (array_unique($languages) as $language) {
            foreach (KeyFacts::notHeardTwice(rtrim($first), rtrim($second), $language) as $doubt) {
                $words = $doubt->second === null ? null : [$wordAt($doubt->second->start), $wordAt(max($doubt->second->start, $doubt->second->end - 1))];
                // Words that only the second engine heard: "twenty um" beside nothing, "20 sixty um" beside "20".
                $isMore = $words !== null && $words[1] - $words[0] >= ($doubt->first === null ? 0 : count(WordAlign::tokens($doubt->first->text)));
                $isMore = $isMore && ! array_any(array_intersect_key($own, $languages), static fn (array $at, int $i): bool => $languages[$i] !== $language && $at[0] <= $words[0] && $words[1] <= $at[1] && $isSame($i));
                foreach (array_keys($languages, $language, true) as $i) {
                    $mine = $own[$i] ?? $words;
                    $isIts = ($doubt->first !== null && $doubt->first->start < $places[$i][1] && $doubt->first->end > $places[$i][0])
                        || ($isMore && $words[0] <= $mine[1] + self::BORDER && $words[1] >= $mine[0] - self::BORDER);
                    if ($isIts && $mine !== null) {
                        $readings[$i] = [min($mine[0], $words[0] ?? $mine[0], $readings[$i][0] ?? $mine[0]), max($mine[1], $words[1] ?? $mine[1], $readings[$i][1] ?? $mine[1])];
                    }
                }
            }
        }
        foreach ($readings as $i => [$from, $to]) {
            $segments[$i][DoubleCheck::SECOND_READING] = ['provider' => $engine->value, 'text' => implode(' ', array_slice($heard, $from, $to - $from + 1))];
        }

        return $segments;
    }

    /**
     * The lines that the second engine turned round with a "not" at their beginning, or the first one did: "Is it late? No. | Hosting is
     * included" and "No. No hosting is included". Inside a sentence a "not" that is said twice says the same as one, and so [KeyFacts]
     * takes it; between two lines the second one belongs to the line behind it. A "no" that only answers turns nothing round.
     *
     * @param  array<int, array{0: int, 1: int}>  $places  where each line stands in [$first]
     * @param  array<int, string>  $languages
     * @param  array<int, array{0: int, 1: int}>  $own  the first and the last word of [$second] that each line has
     * @param  Closure(int): int  $wordAt
     * @return array<int, array{0: int, 1: int}> the words of [$second] that are the second reading of such a line
     */
    private static function turnedAtBorders(string $first, string $second, array $places, array $languages, array $own, Closure $wordAt): array
    {
        $readings = [];
        foreach (array_unique($languages) as $language) {
            $nots = static fn (string $text): array => array_filter(KeyFacts::read(rtrim($text), $language), static fn (Fact $fact): bool => $fact->kind === 'not');
            [$mine, $theirs] = [$nots($first), $nots($second)];
            foreach (array_keys($languages, $language, true) as $i) {
                if (! isset($own[$i])) {
                    continue;
                }
                // The two words on each side of the border.
                $wordsBetween = static fn (int $from, int $to): int => count(WordAlign::tokens(mb_substr($first, $from, max(0, $to - $from))));
                $isHere = static fn (Fact $not): bool => $not->start < $places[$i][0] ? $wordsBetween($not->end, $places[$i][0]) < 2 : $wordsBetween($places[$i][0], $not->start) < 2;
                $isThere = static fn (Fact $not): bool => $wordAt($not->start) < $own[$i][0] + 2 && $wordAt($not->end - 1) >= $own[$i][0] - 2;
                $turns = static fn (Fact $not): bool => ! $not->reply;
                $heard = array_filter(array_filter($theirs, $isThere), $turns);
                $more = count($heard) - count(array_filter(array_filter($mine, $isHere), $turns));
                if ($more > 0) {
                    $readings[$i] = [min($own[$i][0], $wordAt(array_last($heard)->start)), $own[$i][1]];
                } elseif ($more < 0) { // without the "no" that only answers, which would look like the "not" of this line
                    $answers = array_filter(array_filter($theirs, $isThere), static fn (Fact $not): bool => $not->reply);
                    $readings[$i] = [min($own[$i][1], max([$own[$i][0], ...array_map(static fn (Fact $not): int => $wordAt($not->end - 1) + 1, $answers)])), $own[$i][1]];
                }
            }
        }

        return $readings;
    }

    /**
     * Saves what was heard, and either queues the check again for the sides that are left ([$wait] seconds from now) or ends it.
     *
     * @param  Left  $left
     * @param  array<int, array<string, mixed>>  $marked  the lines as the engines left them
     * @param  array<int, array{0: SttProviderKey, 1: string|null}>  $heard
     * @param  array<string, int>  $billed
     * @param  string|null  $why  why sides are left
     * @param  SttProviderKey|null  $checker  the engine that was to hear them
     * @return array<string, mixed>
     */
    private function keep(Transcript $transcript, array $left, array $marked, array $heard, array $billed, ?int $wait, ?string $why, ?SttProviderKey $checker): array
    {
        foreach ($billed as $engine => $ms) {
            $key = SttProviderKey::from($engine);
            $this->ledger->recordCheck($transcript, $key, $ms);
            $left['cost'] += $ms / 3_600_000 * $this->settings->priceFor($key, SttUseCase::VoiceNote);
        }
        $left['sides'] = array_values(array_diff($left['sides'], array_keys($heard)));
        $isHeard = $left['provider'] !== null || $why === null;
        $summary = $isHeard ? [
            'provider' => $left['provider'] ?? $checker?->value,
            'tie_breaker' => $left['tie_breaker'],
            'reused_first_run' => $left['reused'],
            ...$left['stats'],
            'cost_usd' => round($left['cost'], 6),
            ...($left['sides'] === [] ? [] : ['not_heard' => $left['sides'], 'skipped' => $why]),
        ] : ['skipped' => $why, ...($checker === null ? [] : ['provider' => $checker->value])];
        $summary['at'] = now()->toAtomString();
        // The engines heard different things altogether (one of them did not transcribe this audio): every line is
        // unsure, so no view smooths over it, and the second engine writes a whole second version beside it, once.
        $wild = $left['sides'] === [] && $left['spoke'] !== [] && array_diff($left['spoke'], $left['stats']['unreliable']) === [];
        if ($wild) {
            $summary['unreliable'] = true;
        }
        if ($wait !== null) {
            $left = [...$left, 'token' => (string) Str::ulid(), 'rounds' => $left['rounds'] + 1];
        }
        $isKept = DB::transaction(function () use ($transcript, $marked, $left, $heard, $summary, $wild, $wait): bool {
            $fresh = Transcript::query()->lockForUpdate()->find($transcript->id);
            if ($fresh === null || self::runOf($fresh) !== $left['run']) {
                return false; // deleted or transcribed anew meanwhile
            }
            $before = $segments = $fresh->segments ?? [];
            foreach ($segments as $i => $line) {
                // A line corrected meanwhile keeps the person's words, unmarked. And what was compared with a correction says nothing about
                // the first words, when they are back by now (TranscriptEditor::restoreOriginal).
                if (! isset($marked[$i], $left['lines'][$i]) || self::textOf($line) !== $left['lines'][$i] || self::textOf($marked[$i]) !== $left['lines'][$i]) {
                    continue;
                }
                $segments[$i] = self::withMarks($line, $marked[$i], $heard[self::sideOf($line)] ?? null, $left['stats']['unreliable'], $wild);
            }
            $meta = array_diff_key($fresh->meta ?? [], [self::LEFT => true]);
            // A word gets a mark after its views were made or begun (a late answer, or a line corrected before the first one): they are made again (ShortNoteCheckJob).
            $isChanged = config('madad.open') === true || TranscriptEditor::plainText($segments) !== TranscriptEditor::plainText($transcript->segments ?? []);
            if ($isChanged && isset($meta['views']) && DoubleCheck::withoutSecondReading($segments) != DoubleCheck::withoutSecondReading($before)) {
                $meta['views'] = self::OLD_VIEWS;
            }
            $fresh->forceFill(['segments' => $segments, 'meta' => $wait === null ? [...$meta, 'short_check' => $summary] : [...$meta, self::LEFT => $left]])->save();

            return true;
        });
        if (! $isKept) {
            return $summary;
        }
        if ($wait !== null) {
            ShortNoteCheckJob::dispatch($transcript->id, $left['token'])->delay(now()->addSeconds($wait));

            return $summary;
        }
        if ($wild) {
            try {
                $summary['second_version'] = app(Retranscriber::class)->start($transcript->captureSession, SttProviderKey::from((string) $left['provider']), $transcript->language)->id;
            } catch (Throwable $e) {
                Log::info('Short-note check: no second version', ['transcript' => $transcript->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
            Transcript::query()->find($transcript->id)?->changeMeta(fn (array $meta): array => [...$meta, 'short_check' => $summary]);
        }

        return $summary;
    }

    /**
     * A line as it is now, with what became known about it: [$answer] is what the second engine heard of its side just now.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $marked
     * @param  array{0: SttProviderKey, 1: string|null}|null  $answer
     * @param  list<int>  $unreliable
     * @return array<string, mixed>
     */
    private static function withMarks(array $line, array $marked, ?array $answer, array $unreliable, bool $wild): array
    {
        $hasText = trim((string) ($line['text'] ?? '')) !== '';
        if ($answer !== null) {
            $line = [...$line, ...array_intersect_key($marked, ['words' => true, 'uncertain' => true, 'check' => true, DoubleCheck::SECOND_READING => true])];
        }
        if ($wild && $hasText) {
            $line['uncertain'] = true;
        }
        if (! isset($answer[1])) {
            return $line; // nobody heard its side
        }
        if (! in_array(self::sideOf($line), $unreliable, true) && ! isset($marked[self::HINDI])) {
            unset($line[DoubleCheck::NOT_HEARD]);
        } elseif ($hasText && config('madad.open') === true) {
            // It listened, and heard nothing or something else altogether: no line of this side is known from two engines. Nor is a line
            // it wrote in Hindi letters, of which we know the sound alone.
            $line[DoubleCheck::NOT_HEARD] = true;
        }

        return $line;
    }

    /**
     * [$line] with what [$engine] heard in its place while other words stood there (TranscriptEditor::withKnown): compared as [compareAll]
     * does it with a whole side, and nobody is asked again. [$marks]: those that the other words got, a `check` among them. One line has
     * few words: when nearly none of them was heard, that is a doubt about the line, and not another recording.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $marks
     * @return array<string, mixed>
     */
    public static function compared(array $line, array $marks, SttProviderKey $engine): array
    {
        $text = (string) ($marks['check']['text'] ?? '');
        $side = self::sideOf($line);
        $marked = self::mark([$line], [$side => $text], $engine);
        if ($marked['stats']['unreliable'] !== []) {
            return [...$line, 'uncertain' => true, ...$marks];
        }
        [$compared] = self::withSecondReadings($marked['segments'], $side, $text, $marked['lines'][$side] ?? [], $engine);
        // It can hold words from beside the line as well, which the check of the line has not.
        $second = $marks[DoubleCheck::SECOND_READING] ?? null;

        return $second === null || isset($compared[DoubleCheck::SECOND_READING]) || ! DoubleCheck::isInDoubt($line, (string) ($second['text'] ?? ''))
            ? $compared : [...$compared, DoubleCheck::SECOND_READING => $second];
    }

    /**
     * Whether a second engine hears, heard or should have heard [$line], in a transcript that has or had a check ([$meta]): this one hears
     * every line, and DoubleCheck those that the first engine was not sure of.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $meta
     */
    public static function wasToHear(array $line, array $meta): bool
    {
        return isset($meta[self::LEFT]) || isset($meta['short_check']['words']) || self::isUnsure($line);
    }

    /**
     * Whether the engine that wrote the line was not sure of it: marked uncertain, or with a word below the confidence threshold.
     * As DoubleCheck asks it, but of a very short line too: here nothing is cut out.
     *
     * @param  array<string, mixed>  $line
     */
    private static function isUnsure(array $line): bool
    {
        return trim((string) ($line['text'] ?? '')) !== '' && (($line['uncertain'] ?? false) === true
            || array_any((array) ($line['words'] ?? []), static fn (mixed $w): bool => is_array($w) && Word::isUncertain($w['confidence'] ?? null)));
    }

    /**
     * The words of a text as WordAlign::tokens counts them, each with the signs that stand alone behind it: "50 %", "costs $ 500".
     *
     * @return list<string>
     */
    private static function withSigns(string $text): array
    {
        $words = [];
        $before = '';
        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            if (WordAlign::key($word) !== '') {
                $words[] = $before.$word;
                $before = '';
            } elseif ($words === []) {
                $before .= $word.' ';
            } else {
                $words[array_key_last($words)] .= ' '.$word;
            }
        }

        return $words;
    }

    /** @param  array<string, mixed>  $line */
    private static function sideOf(array $line): int
    {
        return (int) ($line['channel'] ?? 1) === 2 ? 2 : 1;
    }

    /** @param  array<string, mixed>  $line */
    private static function textOf(array $line): string
    {
        return sha1((string) ($line['text'] ?? ''));
    }

    /** One run of an engine: a transcript that is made anew is another one, in the same row. */
    private static function runOf(Transcript $transcript): string
    {
        return $transcript->provider.'@'.($transcript->completed_at?->getTimestamp() ?? 0);
    }

    /** The seconds to wait when [$e] says that the engine has no room now (its rate limits); null for a real failure. */
    private static function noRoom(Throwable $e): ?int
    {
        return match (true) {
            $e instanceof ProviderBusy => max(EngineWait::MIN_SECONDS, $e->retryAfterSeconds),
            $e instanceof RequestException && $e->response->status() === 429 => max(EngineWait::MIN_SECONDS, EngineWait::retryAfter($e->response) ?? self::BUSY_SECONDS),
            default => null,
        };
    }

    /**
     * One side heard by [$engine]; its billed audio is added to [$billed].
     *
     * @param  array<string, int>  $billed
     * @return string|null null when there is no sound of it, so that nobody was asked
     */
    private function hear(SttProviderKey $engine, ?string $wav, Transcript $transcript, array &$billed): ?string
    {
        $driver = $this->stt->driver($engine);
        if ($wav === null || ! $driver instanceof ClipTranscriber) {
            return null;
        }
        $seconds = max(0.5, (float) $this->prep->durationSeconds($wav));
        $answer = $driver->transcribeClip($wav, $seconds, $transcript->language);
        $billed[$engine->value] = ($billed[$engine->value] ?? 0) + (int) $answer['billed_ms'];

        return (string) $answer['text'];
    }

    /**
     * Marks the words [$heard] (the second engine's text per channel) disagrees on. With [$tieHeard], a third engine's
     * text per channel decides: on the first engine's side the word is not unsure (the other version stays as `alt`);
     * on the second's it is unsure and "probably" that word; otherwise it is unsure with both versions. A line with any
     * disagreement keeps the second engine's whole line as `check`, as the line-level double-check does.
     *
     * @param  array<int, array<string, mixed>>  $segments
     * @param  array<int, string>  $heard
     * @param  array<int, string>  $tieHeard
     * @return array{segments: array<int, array<string, mixed>>, lines: array<int, array<int, int>>, stats: array{words: int, disputed: int, probably: int, kept: int, unreliable: list<int>, disputed_channels: list<int>}}
     */
    public static function mark(array $segments, array $heard, SttProviderKey $checker, array $tieHeard = [], ?SttProviderKey $tie = null): array
    {
        $stats = ['words' => 0, 'disputed' => 0, 'probably' => 0, 'kept' => 0, 'unreliable' => [], 'disputed_channels' => []];
        $lines = []; // of each side: the line of each word that the second engine heard
        foreach ($heard as $channel => $text) {
            // The first engine's words on this side, each with where it lives (line, word or null for a line without words).
            $refs = [];
            $mine = [];
            foreach ($segments as $i => $s) {
                if (((int) ($s['channel'] ?? 1) === 2 ? 2 : 1) !== $channel || isset($s['flag'])) {
                    continue;
                }
                $words = array_values(array_filter((array) ($s['words'] ?? []), 'is_array'));
                if ($words !== []) {
                    foreach ($words as $j => $w) {
                        if (WordAlign::key((string) ($w['text'] ?? '')) !== '') {
                            $refs[] = [$i, $j];
                            $mine[] = (string) $w['text'];
                        }
                    }
                } else {
                    foreach (WordAlign::tokens((string) ($s['text'] ?? '')) as $token) {
                        $refs[] = [$i, null];
                        $mine[] = $token;
                    }
                }
            }
            if ($mine === []) {
                continue;
            }
            $stats['words'] += count($mine);
            $disputedBefore = $stats['disputed'];
            $other = WordAlign::tokens($text);
            // Compared with its prices written like the mended ones of the first engine (RiyalWords); shown as it wrote them.
            $ops = WordAlign::align($mine, WordAlign::tokens(RiyalWords::asMended($text, $segments)));
            if ($other === [] || WordAlign::agreement($ops) < self::MIN_AGREEMENT) {
                $stats['unreliable'][] = $channel; // it heard something else, or nothing: no word is marked on its say-so

                continue;
            }
            // What the third engine heard at each of my words (only when it is asked).
            $third = [];
            if (isset($tieHeard[$channel])) {
                $tieTokens = WordAlign::tokens(RiyalWords::asMended($tieHeard[$channel], $segments));
                foreach (WordAlign::align($mine, $tieTokens) as $o) {
                    if ($o['a'] !== null) {
                        $third[$o['a']] = $o['b'] === null ? '' : $tieTokens[$o['b']];
                    }
                }
            }
            // The second engine's words per line (for `check`), and the words it disputes.
            $lineHeard = [];
            $lastLine = $refs[0][0];
            $disputedLines = [];
            foreach ($ops as $o) {
                $line = $o['a'] !== null ? $refs[$o['a']][0] : $lastLine;
                $lastLine = $line;
                if ($o['b'] !== null) {
                    $lineHeard[$line][] = $other[$o['b']];
                    $lines[$channel][$o['b']] = $line;
                }
                if ($o['op'] === 'same' || $o['op'] === 'ins') {
                    if ($o['op'] === 'ins') {
                        $disputedLines[$line] = true;
                    }

                    continue;
                }
                $a = (int) $o['a'];
                $alt = $o['b'] === null ? '' : $other[$o['b']];
                [$i, $j] = $refs[$a];
                $disputedLines[$i] = true;
                $verdict = 'unsure';
                if (array_key_exists($a, $third)) {
                    $verdict = match (WordAlign::key($third[$a])) {
                        WordAlign::key($mine[$a]) => 'kept',
                        WordAlign::key($alt) => $alt === '' ? 'unsure' : 'probably',
                        default => 'unsure',
                    };
                }
                $stats[$verdict === 'kept' ? 'kept' : 'disputed']++;
                if ($verdict === 'probably') {
                    $stats['probably']++;
                }
                if ($j === null) {
                    $segments[$i]['uncertain'] = $segments[$i]['uncertain'] ?? true;

                    continue;
                }
                $word = $segments[$i]['words'][$j];
                $word['alt'] = $alt;
                $word['alt_by'] = $checker->value;
                if ($verdict !== 'kept') {
                    $confidence = is_numeric($word['confidence'] ?? null) ? (float) $word['confidence'] : 1.0;
                    $word['confidence'] = min($confidence, self::UNSURE_CONFIDENCE);
                }
                if ($verdict === 'probably') {
                    $word['probably'] = $alt;
                }
                if ($tie !== null && array_key_exists($a, $third)) {
                    $word['tie_by'] = $tie->value;
                }
                $segments[$i]['words'][$j] = $word;
            }
            foreach (array_keys($disputedLines) as $i) {
                $segments[$i]['check'] = ['provider' => $checker->value, 'label' => $checker->getLabel(), 'text' => implode(' ', $lineHeard[$i] ?? [])];
                $unsure = array_filter((array) ($segments[$i]['words'] ?? []), fn ($w): bool => is_array($w) && Word::isUncertain($w['confidence'] ?? null));
                if ($unsure !== [] || ($segments[$i]['words'] ?? []) === []) {
                    $segments[$i]['uncertain'] = true;
                }
            }
            if ($stats['disputed'] > $disputedBefore) {
                $stats['disputed_channels'][] = $channel;
            }
        }

        return ['segments' => $segments, 'lines' => $lines, 'stats' => $stats];
    }
}

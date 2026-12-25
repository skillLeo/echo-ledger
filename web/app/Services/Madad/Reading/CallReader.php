<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Enums\SourceApp;
use App\Exceptions\ApiError;
use App\Jobs\ReadForFactsJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Transcript;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Where;
use App\Services\SettingsRepository;
use App\Services\Usage\PaidCall;
use Closure;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads one call or voice note that was taken for it: the model points, the gates look, the saver saves. A long one goes in
 * parts, each with its own question and its own transaction. Whatever goes wrong ends here with a fixed word: an error can
 * hold a line of the call, so its text goes nowhere.
 *
 * @phpstan-import-type Taken from ProjectFacts
 *
 * @phpstan-type Going array{taken: Taken, part: int, key: string, again?: int}
 */
final class CallReader
{
    /**
     * So many lines are asked about at once, and so many of them again with the next ones: a yes may stand behind the cut. Each
     * line belongs to one part, the one that sees more of what is around it.
     */
    public const PART = 450;

    public const COMMON = 20;

    /** What was busy, or whose job never came back, is tried so often; after that somebody has to ask for it. */
    private const TRIES = 3;

    public function __construct(
        private readonly FactModel $model,
        private readonly ClientWorkspace $workspace,
        private readonly Saver $saver,
        private readonly SettingsRepository $settings,
    ) {}

    /**
     * @param  Going|null  $going  a part of a call that is being read; null: from its beginning
     * @return string|null the fixed word why it was not read; null when it was, or when it is another job's by now
     */
    public function read(ProjectFacts $door, Client $file, User $person, CaptureSession $session, Transcript $transcript, ?array $going): ?string
    {
        $segments = $transcript->segments ?? [];
        $hash = self::hash($segments);
        $source = self::source($session, $transcript);
        $part = $going['part'] ?? 0;
        $taken = $going === null ? $door->takeToRead($source, ['text_hash' => $hash, 'reader' => 'kf-'.Book::data()['version'], 'prompt' => $this->model->version()]) : $going['taken'];
        if ($taken === null || $taken['text_hash'] !== $hash) {
            return null;
        }
        $over = function (string $state, string $why, bool $asked = true) use ($door, $taken, $part): string {
            $door->wasRead($taken, $state, ['reason' => $why, 'asked' => $asked], $part === 0);

            return $why;
        };
        // The first part is taken once (takeToRead); the job of another one may come twice.
        $isFirst = $going === null || Cache::add('madad-read:'.$going['key'], now()->getTimestamp(), now()->addDay());
        if (! $isFirst && now()->getTimestamp() - (int) Cache::get('madad-read:'.$going['key']) <= ReadForFactsJob::SECONDS) {
            return null; // Another worker has it.
        }
        try {
            // Its worker died with this very question, maybe because of it: never asked, and paid, over and over.
            if (! $isFirst || $taken['try'] > self::TRIES) {
                return $over('failed', 'lost');
            }
            // Taken anew while this part stood in the queue: asking it would be paid for nothing.
            if ($going !== null && ! $door->isBeingRead($taken)) {
                return null;
            }
            $lines = Lines::ofCall($segments, $taken['my_speaker']);
            if (array_filter($lines, static fn (Line $line): bool => $line->clear) === []) {
                return $over('skipped', 'empty');
            }
            $from = $part * (self::PART - self::COMMON);
            $isLast = $from + self::PART >= count($lines);
            $claims = PaidCall::forProject($file, $session->id, fn (): Claims => $this->model->read($source['source_type'], array_slice($lines, $from, self::PART), $door->topics(),
                fn (array $worst, Closure $call): array => $this->workspace->spend(['user' => (int) $file->user_id, 'workspace' => (int) $file->workspace_id, 'client' => $file->id, 'session' => $session->id], 'call_facts', $worst, $call)));
            $claims = self::ofPart($claims, array_slice($lines, $from, self::PART), $part === 0, $isLast)->where($lines);
            $on = $this->day($session, $person);
            $passed = Gates::run($source['source_type'], $lines, $claims->claims, $on);
            $next = static fn (): mixed => ReadForFactsJob::dispatch($file->id, (int) $file->workspace_id, (int) $file->user_id, ['taken' => $taken, 'part' => $part + 1, 'key' => (string) Str::ulid()]);

            $this->saver->save($door, $taken, $claims, $passed, $this->columns($file, $person, $session, $transcript), self::same($transcript, $hash), $part === 0, $isLast,
                $isLast ? null : $next, $isLast && $taken['my_speaker'] === null && self::voices($segments) !== [] ? 'who' : null);

            return null;
        } catch (NotRead $e) {
            if ($going !== null && $e->later && ($going['again'] ?? 0) + 1 < self::TRIES && $door->isBeingRead($taken)) {
                // The parts before it are read and paid: only this one is asked again.
                ReadForFactsJob::dispatch($file->id, (int) $file->workspace_id, (int) $file->user_id, [...$going, 'again' => ($going['again'] ?? 0) + 1, 'key' => (string) Str::ulid()])
                    ->delay(now()->addMinutes(ReadForFacts::BUSY_MINUTES));

                return $e->why;
            }

            return $over($going === null && $e->later && $taken['try'] < self::TRIES ? 'waiting' : 'failed', $e->why);
        } catch (ApiError $e) {
            // Nothing was asked: no key, turned off, or the money of the month is used up. It waits for better days.
            return $over('waiting', $e->apiCode() === 'ai_budget_reached' ? 'money' : 'key', asked: false);
        } catch (Throwable $e) {
            Log::warning('A call was not read for facts', ['recording' => $session->id, 'error' => $e::class]);

            return $over('failed', 'error');
        }
    }

    /**
     * Words of a call that was read were corrected: the gates run once more on what was found there, by code and for nothing.
     * First on the words as they were quoted, then on the whole line, which may say another value now.
     */
    public function lookAgain(ProjectFacts $door, Client $file, User $person, CaptureSession $session, Transcript $transcript): bool
    {
        $segments = $transcript->segments ?? [];
        $me = $door->mySpeaker($session->id, $transcript->id);
        $lines = Lines::ofCall($segments, $me);
        $type = self::source($session, $transcript)['source_type'];
        $on = $this->day($session, $person);
        $words = array_map(static fn (array $topic): array => array_values(array_unique([...array_values($topic['names']), ...array_merge([], ...array_values($topic['words']))])), array_column($door->topics(), null, 'id'));
        $columns = $this->columns($file, $person, $session, $transcript);
        $now = [];
        foreach ($door->toLookAt($session->id, $transcript->id) as $fact) {
            $line = $lines[$fact['source']['line']] ?? null;
            $found = null;
            foreach ($line === null ? [] : array_unique([$fact['quote'], $line->text]) as $quote) {
                $yes = $lines[$fact['answer']['segment_index'] ?? -1] ?? null;
                $claim = new Claim($line->ref, $quote, $fact['kind'], $fact['status'] === 'said' ? 'said' : 'offered', topic: $fact['topic_id'], topicWords: $words[$fact['topic_id'] ?? ''] ?? [],
                    yesRef: $yes?->ref, yesQuote: $yes === null ? null : (string) $fact['answer']['quote']);
                $found ??= Gates::run($type, $lines, [$claim], $on)->facts[0] ?? null;
            }
            $now[$fact['id']] = $found === null ? null : [...$found->columns(), ...$columns($found)];
        }

        return $door->lookedAgain($session->id, $transcript->id, $now, ['text_hash' => self::hash($segments), 'reason' => $me === null && self::voices($segments) !== [] ? 'who' : null],
            self::same($transcript, self::hash($segments)));
    }

    /**
     * The call as the door names it.
     *
     * @return array{source_type: string, capture_session_id: string, transcript_id: string, happened_at: Carbon}
     */
    public static function source(CaptureSession $session, Transcript $transcript): array
    {
        return ['source_type' => $session->source_app === SourceApp::VoiceNote ? 'voice_note' : 'call', 'capture_session_id' => $session->id, 'transcript_id' => $transcript->id, 'happened_at' => $session->started_at];
    }

    /**
     * The two labels of a recording with one channel, where nobody knows yet which of them is the person. Of one voice or of
     * three there is nothing to ask.
     *
     * @param  array<int, array<string, mixed>>  $segments
     * @return array{0: string, 1: string}|array{}
     */
    public static function voices(array $segments): array
    {
        $lines = Lines::ofCall($segments);
        $labels = array_values(array_unique(array_map(static fn (Line $line): string => (string) $line->speaker, $lines)));

        return count($labels) === 2 && ! in_array('', $labels, true) && array_all($lines, static fn (Line $line): bool => $line->side === null) ? $labels : [];
    }

    /** @param  list<Line>  $lines  those of this part */
    private static function ofPart(Claims $claims, array $lines, bool $isFirst, bool $isLast): Claims
    {
        $half = intdiv(self::COMMON, 2);
        $own = array_slice($lines, $isFirst ? 0 : $half, $isLast ? null : count($lines) - $half - ($isFirst ? 0 : $half));
        $refs = array_flip(array_map(static fn (Line $line): string => $line->ref, $own));

        return new Claims(array_values(array_filter($claims->claims, static fn (Claim $claim): bool => isset($refs[$claim->ref]))), $claims->topics);
    }

    /** @return Closure(Found): array<string, mixed> the columns of a fact that come from the call's own row */
    private function columns(Client $file, User $person, CaptureSession $session, Transcript $transcript): Closure
    {
        $zone = $this->settings->timezoneFor($person);
        $place = Where::of($file);
        $mine = [$zone, (new DateTimeZone($zone))->getLocation()['country_code'] ?? null];
        $theirs = [$place['tz'] ?? $zone, $place['country'] ?? null];

        return static function (Found $found) use ($session, $transcript, $mine, $theirs): array {
            $at = self::moment($session, (int) $found->quote->line->startMs);
            [$zone, $country] = $found->quote->line->side === 'me' ? $mine : $theirs;

            return ['capture_session_id' => $session->id, 'transcript_id' => $transcript->id, 'made_by' => 'after_call', 'happened_at' => $at,
                'value' => Saver::value($found, $at->copy()->setTimezone($zone), $country)];
        };
    }

    /** The day of the call and its hour as the person's own clock showed them; the gates compare them with days in UTC. */
    private function day(CaptureSession $session, User $person): Carbon
    {
        return $session->started_at->copy()->setTimezone($this->settings->timezoneFor($person))->shiftTimezone('UTC');
    }

    /** When a second of the recording was: its clock stands still while it is paused. */
    private static function moment(CaptureSession $session, int $ms): Carbon
    {
        $paused = array_sum(array_map(static fn (array $pause): int => (int) $pause['at_ms'] <= $ms ? (int) $pause['paused_ms'] : 0, $session->pauses ?? []));

        return $session->started_at->copy()->addMilliseconds($ms + $paused);
    }

    /** @return Closure(): bool the words are still these; asked when nobody can change them any more */
    private static function same(Transcript $transcript, string $hash): Closure
    {
        return static fn (): bool => self::hash(Transcript::query()->whereKey($transcript->id)->first(['id', 'segments'])->segments ?? []) === $hash;
    }

    /** @param  array<int, array<string, mixed>>  $segments */
    private static function hash(array $segments): string
    {
        return hash_hmac('sha256', (string) json_encode($segments, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'client-fact-sources|'.config('app.key'));
    }
}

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
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\Facts\Passed;
use App\Services\Madad\Facts\TwoWays;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\LanguageSwitch;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Where;
use App\Services\SettingsRepository;
use App\Services\Usage\PaidCall;
use Closure;
use DateTimeZone;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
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
 * @phpstan-type Going array{taken: Taken, key: string}
 */
final class CallReader
{
    /**
     * So many lines are asked about at once, and so many of them again with the next ones: a yes may stand behind the cut. Each
     * line belongs to one part, the one that sees more of what is around it. The answer about all of them must fit in the time a
     * question has (ClaudeFactModel), also when a price stands in every second line: what is cut off is paid and lost.
     */
    public const PART = 200;

    public const COMMON = 20;

    /** What was busy is tried so often; after that somebody has to ask for it. */
    private const TRIES = 3;

    public function __construct(
        private readonly FactModel $model,
        private readonly Paying $paying,
        private readonly Saver $saver,
        private readonly SettingsRepository $settings,
        private readonly LanguageSwitch $languages,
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
        $taken = $going === null ? $door->takeToRead($source, ['text_hash' => $hash, 'reader' => 'kf-'.Book::data()['version'], 'prompt' => $this->model->version()])
            : $door->takePart($going['taken'], ReadForFactsJob::SECONDS);
        if ($taken === null) {
            return null; // Another worker has it.
        }
        $part = $taken['part'];
        $over = function (string $state, string $why, bool $asked = true) use ($door, $taken, $part, $source, $transcript): string {
            // What the person said yes to in the parts before stays, and its line may have been corrected since.
            $door->wasRead($taken, $state, ['reason' => $why, 'asked' => $asked], $part === 0) && $state === 'failed'
                ? $door->wordsChanged($source['capture_session_id'], $source['transcript_id'], self::now($transcript)) : null;

            return $why;
        };
        // Its worker died with this very question, maybe because of it, and it is paid: nobody asks it once more by himself.
        if ($taken['lost']) {
            return $over('failed', 'lost');
        }
        try {
            $lines = Lines::ofCall($segments, $taken['my_speaker']);
            if (array_filter($lines, static fn (Line $line): bool => $line->clear) === []) {
                return $over('skipped', 'empty');
            }
            // It waits, for nothing, and is read when somebody opens the language (ReadForFacts::nightly). The next one goes on.
            if (! $this->mayRead($file, $person, $session, $lines)) {
                return $over('waiting', LanguageSwitch::REASON, asked: false);
            }
            $from = $part * (self::PART - self::COMMON);
            $isLast = $from + self::PART >= count($lines);
            $claims = PaidCall::forProject($file, $session->id, fn (): Claims => $this->model->read($source['source_type'], array_slice($lines, $from, self::PART), $door->topics(), $this->paying->of($file, 'call_facts', $session->id)));
            $before = $part === 0 ? [] : self::pricesOf($door, $session->id, $transcript->id);
            $on = $this->day($session, $person);
            $through = static function (array $read) use ($claims, $before, $source, $lines, $on): Passed {
                $prices = LostPrice::find($claims, $claims->where($read), $read, $before);

                return $prices->asked(Gates::run($source['source_type'], $lines, $prices->claims->claims, $on));
            };
            $passed = $through($lines);
            // What two engines heard differently is looked for by itself: it changes nothing about what was heard for sure.
            if (array_any($lines, static fn (Line $line): bool => $line->second !== null)) {
                $passed = new Passed($passed->facts, $passed->dropped, $through(array_map(static fn (Line $line): Line => $line->asAsked(), $lines))->doubts);
            }
            // The gates see all it said about these lines, also about those of the part before or after: a price that is put
            // right behind the cut falls as in the middle of a call.
            $passed = self::ofPart($passed, array_slice($lines, $from, self::PART), $part === 0, $isLast);
            $then = static function () use ($door, $file, $taken, $source, $isLast, $transcript): void {
                // In the same transaction, when nobody can change the words any more. A line that was corrected since the call
                // was taken is looked at by code, for nothing: this answer is paid, and it is not asked for again.
                $now = self::now($transcript);
                $now === $taken['text_hash'] && ! $isLast ? null : $door->wordsChanged($source['capture_session_id'], $source['transcript_id'], $now);
                $isLast ? null : ReadForFactsJob::dispatch($file->id, (int) $file->workspace_id, (int) $file->user_id, ['taken' => [...$taken, 'part' => $taken['part'] + 1], 'key' => (string) Str::ulid()]);
            };
            $this->saver->save($door, $taken, $claims, $passed, $this->columns($file, $person, $session, $transcript), first: $part === 0, last: $isLast, then: $then,
                reason: $isLast && $taken['my_speaker'] === null && self::voices($segments) !== [] ? 'who' : null);

            return null;
        } catch (NotRead $e) {
            // The parts before it are read and paid: only this one is asked again.
            return $over($e->later && (! $e->asked || $taken['try'] < self::TRIES) ? 'waiting' : 'failed', $e->why, $e->asked);
        } catch (ApiError $e) {
            // Nothing was asked: no key, turned off, or the money of the month is used up. It waits for better days.
            return $over('waiting', $e->apiCode() === 'ai_budget_reached' ? 'money' : 'key', asked: false);
        } catch (Throwable $e) {
            Log::warning('A call was not read for facts', ['recording' => $session->id, 'error' => $e::class]);

            return $over('failed', 'error');
        }
    }

    /**
     * Whether the languages of this call, as its [$lines] have them, are open for this person. A voice note was no call with
     * captions, and nobody asks.
     *
     * @param  list<Line>  $lines
     */
    public function mayRead(Client $file, User $person, CaptureSession $session, array $lines): bool
    {
        return $session->source_app === SourceApp::VoiceNote || $this->languages->mayRead($person, (int) $file->workspace_id, $lines);
    }

    /**
     * Words of a call that was read were corrected: the gates run once more on what was found there, by code and for nothing.
     * What a corrected sentence can still prove, and about what, says Corrected.
     */
    public function lookAgain(ProjectFacts $door, Client $file, User $person, CaptureSession $session, Transcript $transcript): bool
    {
        $segments = $transcript->segments ?? [];
        $me = $door->mySpeaker($session->id, $transcript->id);
        $both = Lines::ofCall($segments, $me);
        // What the person has confirmed is not held against a second engine any more: they are the one who knows.
        $own = Lines::ofCall(array_map(static fn (array $segment): array => Arr::except($segment, 'check'), $segments), $me);
        // Nor against what they said is right of two readings, however sure the engine was that wrote it. The second reading stands in the
        // words of the second engine.
        $theirs = static function (array $fact, ?Line $line) use ($own): array {
            if ($line === null || ! isset($fact['second']['quote'])) {
                return $own;
            }
            $isOther = $fact['quote'] !== '' && $line->second !== null && ! str_contains($line->text, $fact['quote']) && str_contains($line->second, $fact['quote']);

            return array_replace($own, [$fact['source']['line'] => $own[$fact['source']['line']]->heardAs($isOther ? $line->second : null)]);
        };
        $type = self::source($session, $transcript)['source_type'];
        $on = $this->day($session, $person);
        $topics = array_map(NamedTopic::known(...), array_column($door->topics(), null, 'id'));
        $corrected = new Corrected($topics);
        $columns = $this->columns($file, $person, $session, $transcript);
        $now = $doubts = [];
        $facts = $door->toLookAt($session->id, $transcript->id);
        foreach ($facts as $fact) {
            $line = $both[$fact['source']['line']] ?? null;
            $lines = $fact['checked'] || $fact['outcome'] !== null || $fact['confirmed_at'] !== null ? $theirs($fact, $line) : $both;
            $yes = $lines[$fact['answer']['segment_index'] ?? -1] ?? null;
            $read = static fn (bool $inDoubt): ?array => $corrected->read($fact, $inDoubt ? ($lines[$fact['source']['line']] ?? null)?->asAsked() : $lines[$fact['source']['line']] ?? null, static function (Claim $claim) use ($type, $lines, $on, $columns, $fact, $yes, $inDoubt): ?array {
                $claim = new Claim($claim->ref, $claim->quote, $claim->kind, $claim->status, topic: $claim->topic, topicWords: $claim->topicWords, yesRef: $yes?->ref, yesQuote: $yes === null ? null : (string) $fact['answer']['quote']);
                $passed = Gates::run($type, $lines, [$claim], $on);
                if ($inDoubt) {
                    return $passed->doubts === [] ? null : [...$passed->doubts[0]->columns($columns), 'topic_id' => $claim->topic, 'changes' => null];
                }
                $found = $passed->facts[0] ?? null;
                if ($found === null) {
                    return null;
                }
                $says = [...$found->columns(), ...$columns($found), 'topic_id' => $claim->topic, 'changes' => $found->changes];

                // A day that was kept before its hour had a half of the day is still the same one.
                return isset($says['value']['half']) && Arr::except($says['value'], 'half') == $fact['value'] ? [...$says, 'value' => $fact['value']] : $says;
            });
            $now[$fact['id']] = $read(false);
            // Only what no words prove for sure can be in doubt.
            $now[$fact['id']] === null && $lines === $both ? $doubts[$fact['id']] = $read(true) : null;
        }
        $now = array_replace(LostPrice::again($facts, $now, $topics, $both), array_filter($doubts));

        return $door->lookedAgain($session->id, $transcript->id, $now, ['text_hash' => self::hash($segments), 'reason' => $me === null && self::voices($segments) !== [] ? 'who' : null],
            static fn (): bool => self::now($transcript) === self::hash($segments));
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

    /** @return list<array{topic: NamedTopic, line: int, price: int|float}> what this call was read to say so far about what things cost */
    private static function pricesOf(ProjectFacts $door, string $recordingId, string $transcriptId): array
    {
        $topics = array_column($door->topics(), null, 'id');
        $prices = array_filter($door->toLookAt($recordingId, $transcriptId), static fn (array $fact): bool => $fact['kind'] === 'price' && ! $fact['two_ways'] && isset($topics[$fact['topic_id'] ?? '']) && is_numeric($fact['value']['value'] ?? null));

        return array_values(array_map(static fn (array $fact): array => ['topic' => NamedTopic::known($topics[$fact['topic_id']]), 'line' => (int) $fact['source']['line'], 'price' => $fact['value']['value'] + 0], $prices));
    }

    /** @param  list<Line>  $lines  those of this part */
    private static function ofPart(Passed $passed, array $lines, bool $isFirst, bool $isLast): Passed
    {
        $half = intdiv(self::COMMON, 2);
        $own = array_slice($lines, $isFirst ? 0 : $half, $isLast ? null : count($lines) - $half - ($isFirst ? 0 : $half));
        $refs = array_flip(array_map(static fn (Line $line): string => $line->ref, $own));

        $isOwn = static fn (Found $found): bool => isset($refs[$found->quote->line->ref]);

        return new Passed(array_values(array_filter($passed->facts, $isOwn)), $passed->dropped, array_values(array_filter($passed->doubts, static fn (TwoWays $doubt): bool => $isOwn($doubt->first))));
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

    /** The words as they are in the database now; asked when nobody can change them any more. */
    private static function now(Transcript $transcript): string
    {
        return self::hash(Transcript::query()->whereKey($transcript->id)->first(['id', 'segments'])->segments ?? []);
    }

    /** @param  array<int, array<string, mixed>>  $segments */
    public static function hash(array $segments): string
    {
        return hash_hmac('sha256', (string) json_encode($segments, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'client-fact-sources|'.config('app.key'));
    }
}

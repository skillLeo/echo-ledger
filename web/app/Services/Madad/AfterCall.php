<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SessionStatus;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Services\Madad\Pack\Known;

/**
 * What the page after a call shows (docs/MADAD_API.md, MM-04a): what was promised in it, what is still open with this
 * person, and at most five things that were learned, each with its proof. A yes in a call is no deal: it stands here to be
 * answered with Right, Fix or Not important.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 * @phpstan-import-type TopicRow from ProjectFacts
 * @phpstan-import-type Promise from Known
 */
final readonly class AfterCall
{
    /** A person answers five things after a call, not twenty. */
    public const MOST_LEARNED = 5;

    /** As on the page before a call. */
    public const MOST_OPEN = 6;

    /** So long after its words are there the reading of a call has begun. After that nobody will read it, and the page stops asking. */
    private const BEGINS_WITHIN_SECONDS = 120;

    /** What a call that kept nothing answers: one field, so the page shows its one sentence and nothing beside it. */
    public const KEPT_NOTHING = ['kept' => false, 'reason' => 'keep_nothing', 'state' => 'ready', 'file' => null, 'steps' => [], 'open' => [], 'learned' => []];

    /** @param  list<FactRow>  $heard  of this call, newest said first */
    private function __construct(private Known $known, private array $heard) {}

    /** @return array<string, mixed> */
    public static function of(CaptureSession $call, ?Client $file): array
    {
        $page = ['kept' => true, 'state' => 'ready', 'file' => $file?->only(['id', 'name', 'kind']), 'steps' => [], 'open' => [], 'learned' => []];
        if ($file === null) {
            return [...$page, 'state' => self::isReading($call, false, null) ? 'reading' : 'ready'];
        }
        $known = Known::of($file);
        $heard = $known->door->heardIn($call->id);
        $of = new self($known, $heard['facts']);
        $isReading = self::isReading($call, true, $heard['state']);
        // It waits until somebody opens its language: nobody reads it in the next minutes, and "nothing was agreed" would be a guess.
        if ($heard['state'] === 'waiting' && $known->door->whyItWaits($call->id) === LanguageSwitch::REASON) {
            [$page['reason'], $isReading] = [LanguageSwitch::REASON, false];
        }

        return [...$page, 'state' => $isReading ? 'reading' : 'ready', 'steps' => $of->steps(), 'open' => $of->open(), 'learned' => $of->learned()];
    }

    /**
     * One fact as an app shows it, in the shape of the page before a call. `status` is never "agreed" for a yes that still
     * waits, and `yes_by` is who said that yes.
     *
     * @param  FactRow  $fact
     * @param  array<string, TopicRow>  $topics  by id
     * @param  string  $zone  the person's time zone
     * @return array<string, mixed>
     */
    public static function entry(array $fact, array $topics, string $zone): array
    {
        $topic = $topics[$fact['topic_id'] ?? ''] ?? null;
        $saidYes = $fact['answer'] === null || $fact['said_by'] === null ? null : ($fact['answer']['said_by'] ?? ($fact['said_by'] === 'me' ? 'them' : 'me'));

        return array_filter([
            'id' => $fact['id'],
            'topic' => $topic === null ? null : self::topic($topic),
            'kind' => $fact['kind'],
            'by' => $fact['said_by'],
            'value' => $fact['value'] === null ? null : Known::value($fact['value']),
            'soft' => ($fact['value']['soft'] ?? false) ?: null,
            'tax' => $fact['value']['tax'] ?? null,
            // The hour said with a day, in the form of a time: the value itself is the day alone.
            'time' => isset($fact['value']['time']) ? Known::value(['kind' => 'time', 'value' => $fact['value']['time'], 'unit' => $fact['value']['half'] ?? null])['value'] : null,
            'status' => $fact['status'],
            'yes_by' => $saidYes,
            'answer' => $fact['verdict'],
            'checked' => $fact['checked'] ? null : false,
            'at' => ($fact['happened_at'] ?? $fact['confirmed_at'])?->copy()->setTimezone($zone)->toIso8601String(),
            'proof' => $fact['proof'],
        ], static fn (mixed $part): bool => $part !== null);
    }

    /**
     * @param  TopicRow  $topic
     * @return array{id: string, kind: string, names: array<string, string>}
     */
    public static function topic(array $topic): array
    {
        return ['id' => $topic['slug'], 'kind' => $topic['kind'], 'names' => $topic['names']];
    }

    /** Whether more may still come: its words are being written down, or read for facts. */
    private static function isReading(CaptureSession $call, bool $inFile, ?string $reading): bool
    {
        if ($call->hasNoAudio() || in_array($call->status, [SessionStatus::Failed, SessionStatus::AudioOnly], true)) {
            return false;
        }
        $words = $call->finalTranscript;
        if ($call->status !== SessionStatus::Completed || ! in_array($words?->status, [null, TranscriptStatus::Completed, TranscriptStatus::Failed], true)) {
            return true;
        }
        if (! $inFile || $words?->status !== TranscriptStatus::Completed) {
            return false; // A call in no file is not read for facts, and one without words cannot be.
        }

        return $reading === null
            ? $words->completed_at !== null && $words->completed_at->gt(now()->subSeconds(self::BEGINS_WITHIN_SECONDS))
            : in_array($reading, ['waiting', 'reading'], true);
    }

    /** @return list<array<string, mixed>> what was promised in this call and not kept yet, by both sides: the earliest day first, then those without a day */
    private function steps(): array
    {
        return $this->promises(fromThisCall: true);
    }

    /** @return list<array<string, mixed>> what was promised before this call, and offers nobody answered */
    private function open(): array
    {
        return array_slice([
            ...$this->promises(fromThisCall: false),
            ...array_map(fn (array $fact): array => ['what' => 'offer', ...self::entry($fact, $this->known->topics, $this->known->zone)], $this->known->points()->offers()),
        ], 0, self::MOST_OPEN);
    }

    /** @return list<array<string, mixed>> */
    private function promises(bool $fromThisCall): array
    {
        $today = now($this->known->zone)->toDateString();
        $here = array_column($this->heard, 'id');
        $promises = array_filter($this->known->promises(), static fn (array $promise): bool => in_array($promise['id'], $here, true) === $fromThisCall);
        usort($promises, static fn (array $a, array $b): int => ($a['due'] ?? '9') <=> ($b['due'] ?? '9'));

        return array_map(static fn (array $promise): array => array_filter([
            'what' => 'promise', 'id' => $promise['id'], 'topic' => self::topic($promise['topic']), 'by' => $promise['by'], 'due' => $promise['due'],
            'late' => $promise['due'] !== null && $promise['due'] < $today, 'checked' => $promise['checked'] ? null : false, 'times' => $promise['times'], 'proof' => $promise['proof'],
        ], static fn (mixed $part): bool => $part !== null), $promises);
    }

    /**
     * At most five, one for each topic: first what the other side or the person said yes to, then what was read back, then
     * the rest, the newest first. An answer changes neither the order nor the place, so no card moves under the pointer.
     * Another price than its thing has stands here only with a yes: the page before the next call asks which one is right.
     *
     * @return list<array<string, mixed>>
     */
    private function learned(): array
    {
        $facts = array_filter($this->heard, static fn (array $fact): bool => $fact['kind'] !== 'promise' && $fact['status'] !== 'offered'
            && $fact['proof'] !== [] && (! $fact['in_doubt'] || $fact['status'] === 'accepted') && ($fact['replaced_at'] === null || $fact['verdict'] !== null));
        $rank = static fn (array $fact): int => match (true) {
            self::wasYes($fact) => 0,
            $fact['status'] === 'agreed' => 1,
            $fact['value'] !== null => 2,
            default => 3,
        };
        usort($facts, static fn (array $a, array $b): int => $rank($a) <=> $rank($b)); // Stable: the newest stays first among the same.
        $shown = [];
        foreach ($facts as $fact) {
            $shown[$fact['topic_id'] ?? $fact['id']] ??= $fact;
        }

        return array_values(array_map($this->learnedEntry(...), array_slice($shown, 0, self::MOST_LEARNED)));
    }

    /**
     * A yes in the call that nobody read back, also once the person answered it.
     *
     * @param  FactRow  $fact
     */
    private static function wasYes(array $fact): bool
    {
        return $fact['status'] === 'accepted' || ($fact['status'] === 'agreed' && $fact['closed_by'] === 'user');
    }

    /**
     * @param  FactRow  $fact
     * @return array<string, mixed>
     */
    private function learnedEntry(array $fact): array
    {
        for ($now = $fact; $now !== null && $now['verdict'] === 'fixed' && $now['replaced_by'] !== null;) {
            $now = $this->known->door->fact($now['replaced_by']); // A correction can be corrected again.
        }

        return [...self::entry($fact, $this->known->topics, $this->known->zone), ...($now === null || $now['id'] === $fact['id'] ? [] : ['now' => self::entry($now, $this->known->topics, $this->known->zone)])];
    }
}

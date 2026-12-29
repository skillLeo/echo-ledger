<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Passed;
use App\Services\Madad\Facts\TwoWays;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\SaidDay;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Puts what the gates let through into the project, all of it or nothing: the topics first, then the facts in the order they
 * were said. Nothing is saved when the source was taken by another job since, moved, deleted, or has other words now.
 *
 * @phpstan-import-type Taken from ProjectFacts
 * @phpstan-import-type TopicRow from ProjectFacts
 */
final class Saver
{
    /** Two jobs and the person may want the same rows at one moment. */
    private const ATTEMPTS = 3;

    /** So many letters a topic's short name may have. */
    private const SLUG = 40;

    /**
     * @param  Taken  $taken  what `takeToRead` gave
     * @param  Closure(Found): array<string, mixed>  $source  the columns only the caller knows: the recording or the file, when it was said, who read it
     * @param  (Closure(): bool)|null  $same  the words are still those that were read; asked when nobody can change them any more
     * @param  bool  $first  the first part of the source, or all of it: what an earlier reading found and nobody answered goes
     * @param  bool  $last  no other part follows
     * @param  (Closure(): mixed)|null  $then  done in the same transaction when all is saved: the job for the next part
     * @param  string|null  $reason  a fixed word kept with the source
     * @return int|null how many facts are new; null when nothing was saved
     */
    public function save(ProjectFacts $door, array $taken, Claims $claims, Passed $passed, Closure $source, ?Closure $same = null, bool $first = true, bool $last = true, ?Closure $then = null, ?string $reason = null): ?int
    {
        $rows = [...array_map(static fn (Found $found): array => [$found, [...$found->columns(), ...$source($found)]], $passed->facts),
            ...array_map(static fn (TwoWays $doubt): array => [$doubt->first, $doubt->columns($source)], $passed->doubts)];
        // Of two values in one line the first one was said first. Lines of one moment stay as they came.
        $lines = array_unique(array_map(static fn (array $row): int => spl_object_id($row[0]->quote->line), $rows));
        $at = static fn (array $row): array => [$row[1]['happened_at'], array_search(spl_object_id($row[0]->quote->line), $lines, true), $row[0]->value?->fact?->start];
        usort($rows, static fn (array $a, array $b): int => $at($a) <=> $at($b));

        try {
            return DB::transaction(function () use ($door, $taken, $claims, $passed, $same, $first, $last, $then, $reason, $rows): ?int {
                if (! $door->wasRead($taken, $last ? 'read' : 'reading', ['reason' => $reason, 'kept' => count($passed->facts), 'dropped' => $passed->dropped], $first)) {
                    return null;
                }
                if ($same !== null && ! $same()) {
                    // Thrown, so that what was let go for them stands again.
                    throw new NotRead('words', later: true);
                }
                $new = 0;
                $topics = $door->topics();
                foreach ($rows as [$found, $columns]) {
                    $named = $claims->topics[$found->topic ?? ''] ?? null;
                    $topic = $named === null ? null : $this->topic($door, $topics, $named, $found->kind);
                    $new += $door->addRead([...$columns, 'topic_id' => $topic], $found->changes) === null ? 0 : 1;
                }
                if ($last) {
                    $door->letStand();
                }
                if ($then !== null) {
                    $then();
                }

                return $new;
            }, self::ATTEMPTS);
        } catch (NotRead) {
            return null;
        }
    }

    /**
     * The value of a fact, a promise with the last day that keeps it (`due`): "next week" on a Tuesday is a real day from now
     * on. The day comes from code and from when it was said, never from a model. Without one a promise is never late.
     *
     * @param  CarbonInterface  $on  when it was said, where the speaker is
     * @param  string|null  $country  the speaker's: a week does not end on the same day everywhere
     * @return array<string, mixed>|null
     */
    public static function value(Found $found, CarbonInterface $on, ?string $country): ?array
    {
        $value = $found->value?->toArray();
        if ($found->kind !== 'promise') {
            return $value;
        }
        $line = $found->quote->line;
        $due = SaidDay::when($found->quote->text(), $line->language ?? $line->lang(), $on, $country)->lastMoment()?->toDateString();

        return $due === null ? $value : [...($value ?? []), 'due' => $due];
    }

    /**
     * The topic of a fact of [$kind]. A price and a day of the same website are two topics with one name, or a new day would
     * take the place of the price.
     *
     * @param  list<TopicRow>  $topics  those of the project; a new one is added
     */
    private function topic(ProjectFacts $door, array &$topics, NamedTopic $named, string $kind): string
    {
        $sameKind = array_filter($topics, static fn (array $topic): bool => $topic['kind'] === $kind);
        // The very one that was named goes before another one with the same name.
        $there = array_find($sameKind, static fn (array $topic): bool => $topic['id'] === $named->id) ?? array_find($sameKind, static fn (array $topic): bool => NamedTopic::known($topic)->isCalled($named));
        if ($there !== null) {
            return $there['id'];
        }
        $id = $door->saveTopic(self::slug($named, $kind), $kind, $named->names, 'ai', $named->words);
        $topics = $door->topics();

        return $id;
    }

    /** "website-price": the thing and the kind. A name that is too long keeps its begin and a mark of the whole. */
    private static function slug(NamedTopic $named, string $kind): string
    {
        $name = $named->names['en'] ?? array_values($named->names)[0];
        $slug = Str::slug($name);
        $room = self::SLUG - strlen($kind) - 1;

        return ($slug !== '' && strlen($slug) <= $room ? $slug : trim(substr($slug, 0, $room - 9), '-').'-'.substr(hash('sha256', $name), 0, 8)).'-'.$kind;
    }
}

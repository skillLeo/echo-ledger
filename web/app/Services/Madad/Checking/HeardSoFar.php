<?php

declare(strict_types=1);

namespace App\Services\Madad\Checking;

use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\CallReader;
use App\Services\Madad\TwoValues;
use Illuminate\Support\Str;

/**
 * While a page is made: how far it is, and what was heard already, line by line. For the owner of the call only.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 *
 * @phpstan-type Heard array{at_ms: int, words: string, by: string|null, right: string|null, has_newer: bool, in_doubt: bool, is_checked: bool}
 */
final class HeardSoFar
{
    private const MOST = 12;

    private const LETTERS = 160;

    /**
     * @return array{step: int, lines: list<array{at_ms: int, words: string, by: string|null}>, is_checked: bool} the step: 1 the words are written down, 2 they are read, 3 the page is written; and whether the owner looked at every line
     */
    public static function of(CheckPage $check): array
    {
        [$state, $lines] = self::heard($check);
        $isWritten = $check->call->finalTranscript()->first()?->status === TranscriptStatus::Completed;

        // While it is made only what is sure and stands as it was said: what waits for its owner is asked on the page itself.
        $sure = array_slice(array_values(array_filter($lines, static fn (array $line): bool => ! $line['in_doubt'] && ! $line['has_newer'] && $line['right'] === null)), 0, self::MOST);

        return ['step' => $isWritten ? ($state === 'read' ? 3 : 2) : 1,
            'lines' => array_map(static fn (array $line): array => ['at_ms' => $line['at_ms'], 'words' => Str::limit($line['words'], self::LETTERS, '…'), 'by' => $line['by']], $sure), 'is_checked' => self::isChecked($sure)];
    }

    /**
     * Everything that was heard in the call, whole: its owner can take it with them without a page. No page asks about a doubt then,
     * so the notes hold both prices, and `in_doubt` says which one does not fit to another. What the owner said about it since holds:
     * `right` is what they typed in its place, `has_newer` means that it does not stand by itself any more, and what is not important to them is left out.
     *
     * @return list<Heard>
     */
    public static function notes(CheckPage $check): array
    {
        return self::heard($check)[1];
    }

    /**
     * Whether the owner looked at everything that still stands. If not, it is said beside the lines.
     *
     * @param  list<Heard>  $lines
     */
    public static function isChecked(array $lines): bool
    {
        return array_all($lines, static fn (array $line): bool => $line['is_checked'] || $line['has_newer']);
    }

    /** @return array{0: string|null, 1: list<Heard>} how far the reading is, and what was heard. A quote that is not in the words of the call any more is left out */
    private static function heard(CheckPage $check): array
    {
        $file = $check->file;
        $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
        $heard = $door->heardIn($check->call->id);
        $lines = [];
        foreach ($heard['facts'] as $fact) {
            $now = self::now($door, $fact);
            if ($fact['source']['start_ms'] === null || $now['verdict'] === 'not_important') {
                continue;
            }
            $again = $now['replaced_at'] === null ? $now : self::again($door, $now);
            $lines[] = ['at_ms' => (int) $fact['source']['start_ms'], 'words' => trim($fact['quote']), 'by' => $fact['said_by'], 'right' => $now['quote'] === $fact['quote'] ? null : trim($now['quote']),
                'has_newer' => $again === null, 'in_doubt' => $now['in_doubt'] || ($now['second'] !== null && $now['verdict'] === null), 'is_checked' => $now['checked'] || ($again['checked'] ?? false)];
        }
        usort($lines, static fn (array $one, array $other): int => $one['at_ms'] <=> $other['at_ms']);

        return [$heard['state'], $lines];
    }

    /**
     * The fact as its owner left it: what they typed in its place, also when they typed again, or their own entry that says the same.
     *
     * @param  FactRow  $fact
     * @return FactRow
     */
    private static function now(ProjectFacts $door, array $fact): array
    {
        while ($fact['replaced_by'] !== null && ($next = $door->fact($fact['replaced_by'])) !== null) {
            $isTheirs = $fact['verdict'] === 'fixed' || ($fact['verdict'] === 'right' && $next['source']['type'] === 'user' && $next['quote'] === $fact['quote'] && $next['value'] == $fact['value']);
            if (! $isTheirs) {
                break;
            }
            $fact = $next;
        }

        return $fact;
    }

    /**
     * What stands today in the place of a fact, when it says the same: the same price was agreed once more, or picked. Null when it is
     * another one, when it was called off since, and when that cannot be told.
     *
     * @param  FactRow  $fact
     * @return FactRow|null
     */
    private static function again(ProjectFacts $door, array $fact): ?array
    {
        for ($now = $fact; $now !== null && $now['replaced_at'] !== null;) {
            $now = $now['replaced_by'] === null ? null : $door->fact($now['replaced_by']);
        }

        return $now !== null && $now['verdict'] !== 'not_important' && ($now['status'] === 'cancelled') === ($fact['status'] === 'cancelled')
            && $now['value'] !== null && $fact['value'] !== null && TwoValues::isSame($now['value'], $fact['value']) ? $now : null;
    }

    /**
     * The two voices of a recording with one channel, each with its first lines that say something.
     *
     * @return list<array{voice: string, lines: list<array{at_ms: int, words: string}>}>
     */
    public static function voices(CaptureSession $call): array
    {
        $segments = $call->finalTranscript()->first()->segments ?? [];
        $lines = Lines::ofCall($segments);

        return array_map(static function (string $voice) use ($lines): array {
            $own = array_values(array_filter($lines, static fn (Line $line): bool => $line->speaker === $voice));
            $long = array_values(array_filter($own, static fn (Line $line): bool => count(preg_split('/\s+/u', trim($line->text)) ?: []) >= 4)) ?: $own;

            return ['voice' => $voice, 'lines' => array_map(static fn (Line $line): array => ['at_ms' => (int) $line->startMs, 'words' => Str::limit(trim($line->text), self::LETTERS, '…')], array_slice($long, 0, 2))];
        }, CallReader::voices($segments));
    }
}

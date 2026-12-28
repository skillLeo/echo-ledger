<?php

declare(strict_types=1);

namespace App\Services\Madad\Checking;

use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\CallReader;
use Illuminate\Support\Str;

/** While a page is made: how far it is, and what was heard already, line by line. For the owner of the call only. */
final class HeardSoFar
{
    private const MOST = 12;

    private const LETTERS = 160;

    /**
     * @return array{step: int, lines: list<array{at_ms: int, words: string, by: string|null}>} the step: 1 the words are written down, 2 they are read, 3 the page is written
     */
    public static function of(CheckPage $check): array
    {
        [$state, $lines] = self::heard($check);
        $isWritten = $check->call->finalTranscript()->first()?->status === TranscriptStatus::Completed;

        // While it is made only what is sure: what waits for its owner is asked on the page itself.
        $sure = array_filter($lines, static fn (array $line): bool => ! $line['in_doubt']);

        return ['step' => $isWritten ? ($state === 'read' ? 3 : 2) : 1,
            'lines' => array_map(static fn (array $line): array => ['at_ms' => $line['at_ms'], 'words' => Str::limit($line['words'], self::LETTERS, '…'), 'by' => $line['by']], array_slice(array_values($sure), 0, self::MOST))];
    }

    /**
     * Everything that was heard in the call, whole: its owner can take it with them without a page. No page asks about a doubt then,
     * so the notes hold both prices, and `in_doubt` says which one does not fit to another.
     *
     * @return list<array{at_ms: int, words: string, by: string|null, in_doubt: bool}>
     */
    public static function notes(CheckPage $check): array
    {
        return self::heard($check)[1];
    }

    /** @return array{0: string|null, 1: list<array{at_ms: int, words: string, by: string|null, in_doubt: bool}>} how far the reading is, and what was heard. A quote that is not in the words of the call any more is left out */
    private static function heard(CheckPage $check): array
    {
        $file = $check->file;
        $heard = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id)->heardIn($check->call->id);
        $lines = array_map(static fn (array $fact): array => ['at_ms' => (int) $fact['source']['start_ms'], 'words' => trim($fact['quote']), 'by' => $fact['said_by'], 'in_doubt' => $fact['in_doubt'] || $fact['second'] !== null],
            array_filter($heard['facts'], static fn (array $fact): bool => $fact['source']['start_ms'] !== null));
        usort($lines, static fn (array $one, array $other): int => $one['at_ms'] <=> $other['at_ms']);

        return [$heard['state'], $lines];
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

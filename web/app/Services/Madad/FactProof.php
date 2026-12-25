<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\ClientFact;
use Illuminate\Support\Carbon;

/**
 * Where a fact was said or written, as the call record writes a proof (docs/MADAD_CONTRACT.md, 6.1), so a card, a page
 * and the call pack show it unchanged. Every quote, minute, date, page and file name comes from the database.
 *
 * An empty list means that the proof cannot be shown whole, so nothing may stand on the fact.
 */
final class FactProof
{
    /** What the facts are loaded with, so that many of them ask the database once. */
    public const WITH = ['captureSession.primaryRecording', 'clientFile:id,name'];

    /**
     * @param  string  $zone  the person's time zone
     * @return list<array<string, int|string|bool>>
     */
    public static function of(ClientFact $fact, string $zone): array
    {
        return match ($fact->source_type) {
            'call', 'voice_note' => self::spoken($fact, $zone),
            'document' => $fact->clientFile === null ? [] : [self::known([
                'kind' => 'document', 'file_id' => $fact->client_file_id, 'name' => $fact->clientFile->name, 'page' => $fact->page,
                'quote' => $fact->quote, 'quote_lang' => $fact->language, 'at' => self::at($fact->happened_at, $zone),
            ])],
            'user' => self::ownWord($fact, $zone),
            default => [],
        };
    }

    /**
     * The same question without the words, for many facts at once whose proof opens (ClientFact::scopeWithOpenProof): true
     * when `of` has something to show. It needs source_type, said_by, start_ms, end_ms and confirmed_at.
     */
    public static function isWhole(ClientFact $fact): bool
    {
        return match ($fact->source_type) {
            'call', 'voice_note' => self::hasPlace($fact) || $fact->confirmed_at !== null,
            'document', 'user' => true,
            default => false,
        };
    }

    /**
     * It is known who said it, from when to when.
     *
     * @phpstan-assert-if-true !null $fact->said_by
     * @phpstan-assert-if-true !null $fact->start_ms
     * @phpstan-assert-if-true !null $fact->end_ms
     */
    private static function hasPlace(ClientFact $fact): bool
    {
        return $fact->said_by !== null && $fact->start_ms !== null && $fact->end_ms !== null;
    }

    /**
     * The line with the value and, when there is one, the line with the other side's yes. Without knowing who spoke only
     * the person's own word is left: they said that it is right.
     *
     * @return list<array<string, int|string|bool>>
     */
    private static function spoken(ClientFact $fact, string $zone): array
    {
        $call = $fact->captureSession;
        if ($call === null || ! self::hasPlace($fact)) {
            return $fact->confirmed_at === null ? [] : self::ownWord($fact, $zone);
        }
        $playable = $call->audio_deleted_at === null && $call->primaryRecording?->isReady() === true;
        $said = $fact->happened_at ?? $call->started_at->copy()->addMilliseconds($fact->start_ms);
        $line = static fn (string $by, string $quote, int $from, int $to): array => self::known([
            'kind' => $fact->source_type, 'recording_id' => $call->id, 'start_ms' => $from, 'end_ms' => $to, 'said_by' => $by, 'quote' => $quote,
            'quote_lang' => $fact->language, 'at' => self::at($said->copy()->addMilliseconds($from - $fact->start_ms), $zone), 'playable' => $playable,
        ]);
        $yes = $fact->answer ?? [];
        $proof = [$line($fact->said_by, $fact->quote, $fact->start_ms, $fact->end_ms)];
        if (is_string($yes['quote'] ?? null) && is_int($yes['start_ms'] ?? null)) {
            $proof[] = $line($yes['said_by'] ?? ($fact->said_by === 'me' ? 'them' : 'me'), $yes['quote'], $yes['start_ms'], (int) ($yes['end_ms'] ?? $yes['start_ms']));
        }

        return $proof;
    }

    /** @return list<array<string, int|string|bool>> */
    private static function ownWord(ClientFact $fact, string $zone): array
    {
        return [self::known(['kind' => 'user', 'text' => $fact->quote, 'at' => self::at($fact->confirmed_at ?? $fact->happened_at ?? $fact->created_at, $zone)])];
    }

    private static function at(?Carbon $time, string $zone): ?string
    {
        return $time?->copy()->setTimezone($zone)->toIso8601String();
    }

    /**
     * @param  array<string, int|string|bool|null>  $entry
     * @return array<string, int|string|bool>
     */
    private static function known(array $entry): array
    {
        return array_filter($entry, static fn (int|string|bool|null $part): bool => $part !== null);
    }
}

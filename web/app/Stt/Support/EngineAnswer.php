<?php

declare(strict_types=1);

namespace App\Stt\Support;

use App\Stt\Exceptions\ProviderJobFailed;
use Closure;
use Illuminate\Support\Sleep;

/**
 * An engine's "200 OK" that has to carry the words. When it cannot be read (cut in the middle, not JSON), or has no field
 * for the words, the engine failed: such an answer says nothing about the recording, so it never becomes a finished,
 * empty transcript with its minutes counted. An answer that says nobody spoke (the field is there and empty) is a good
 * one. Pure but for read(); unit-tested.
 */
final class EngineAnswer
{
    /** How often an answer the engine keeps is read before the engine counts as failed. */
    public const READS = 3;

    /**
     * Whether an answer carries a transcript: its words (or lines) in [$list], or a clear "nothing was said". [$text] is
     * the answer's whole text, null when it gives none; text without words, or no field at all, is a broken answer.
     */
    public static function holdsWords(mixed $list, mixed $text): bool
    {
        $said = is_string($text) ? trim($text) : null;

        return is_array($list) ? $list !== [] || $said === null || $said === '' : $said === '';
    }

    /** The failure of an engine that answered without a transcript; the next engine takes over, as after a refusal. */
    public static function broken(string $engine): ProviderJobFailed
    {
        return new ProviderJobFailed($engine.' sent an answer without a readable transcript.');
    }

    /**
     * Reads an answer the engine keeps, again after a moment when it is broken: the words are there and paid for, and
     * the cut was on the way. [$read] gives null when the engine has no answer yet.
     *
     * @param  Closure(): (array<string, mixed>|null)  $read
     * @param  Closure(array<string, mixed>): bool  $good
     * @return array<string, mixed>|null
     */
    public static function read(string $engine, Closure $read, Closure $good): ?array
    {
        for ($try = 1; ; $try++) {
            $answer = $read();
            if ($answer === null || $good($answer)) {
                return $answer;
            }
            if ($try === self::READS) {
                throw self::broken($engine);
            }
            Sleep::for($try)->seconds();
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Stt;

use App\Services\ReplacedWords;
use App\Services\ShortNoteCheck;
use App\Services\Views\SoundCheck;
use App\Stt\Data\Word;
use App\Support\HindiLetters;
use App\Support\UnsureMarkers;
use Closure;

/**
 * Lines of a transcript that an engine wrote in Hindi letters, in Urdu letters and with their marks. Hindi letters do not say
 * how Urdu spells a word, so every word that had them is unsure, in each app, view, copy and export (App\Support\UnsureMarkers).
 */
final class HindiLines
{
    /**
     * Whether [$line] has Hindi letters, in its text or in the words it was made of.
     *
     * @param  array<string, mixed>  $line
     */
    public static function has(array $line): bool
    {
        return HindiLetters::has(implode(' ', [(string) ($line['text'] ?? ''), ...array_column(self::words($line['words'] ?? []), 'text')]));
    }

    /**
     * Whether [$line] came in Hindi letters and nobody has corrected it since.
     *
     * @param  array<string, mixed>  $line
     */
    public static function isUnsure(array $line): bool
    {
        return isset($line['raw_text']) && ($line['uncertain'] ?? false) === true;
    }

    /**
     * The text of [$line] where only text is read, a Library row or a question about the calls: one that came in Hindi
     * letters says itself what is not sure in it, "[?word]".
     *
     * @param  array<string, mixed>  $line
     */
    public static function said(array $line): string
    {
        return self::isUnsure($line) ? UnsureMarkers::mark($line, UnsureMarkers::settings()['threshold']) : (string) ($line['text'] ?? '');
    }

    /**
     * [$text], a view of [$line] (TranscriptViews), with the marks of the line. [$inOrder]: it says the same words in other
     * letters, so each mark stands on its own word. A translation may turn them round and is one mark from end to end.
     *
     * @param  array<string, mixed>  $line
     */
    public static function inView(array $line, string $text, bool $inOrder): string
    {
        $threshold = UnsureMarkers::settings()['threshold'];
        $said = SoundCheck::words(UnsureMarkers::mark($line, $threshold));
        $unsure = array_keys(array_filter($said, static fn (string $word): bool => str_contains($word, '[?')));
        if ($unsure === []) {
            return $text; // only the full stop was Hindi
        }
        $words = self::oneMark(['text' => $text]);
        if ($inOrder && ! isset($line['flag'])) {
            $words = [];
            $shown = SoundCheck::words($text);
            foreach (SoundCheck::align($said, $shown) as [$from, $to]) {
                // What stands for no word of the line, as a currency that moved, is not sure either.
                $isSure = $from !== [] && array_intersect($from, $unsure) === [];
                foreach ($to as $at) {
                    $words[] = ['text' => $shown[$at], 'confidence' => $isSure ? null : ShortNoteCheck::UNSURE_CONFIDENCE];
                }
            }
        }

        return UnsureMarkers::mark(['text' => $text, 'words' => $words], $threshold);
    }

    /**
     * [$line] in Urdu letters and unsure; `raw_text` keeps what the engine wrote. With [$whole] it is one mark from end to
     * end, otherwise each word that had Hindi letters has its own.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    public static function inUrdu(array $line, bool $whole): array
    {
        $heard = (string) ($line['text'] ?? '');
        $new = [...$line, 'raw_text' => $heard, 'text' => HindiLetters::inUrdu($heard), 'uncertain' => true];
        if ($whole) {
            return [...$new, 'words' => self::oneMark($new)];
        }
        $words = self::words($line['words'] ?? []);
        $written = self::written($words);
        if (! self::spell($written, $new['text'])) {
            // An engine that times no words, or others than the line has: the line's own ones, each with the time of the line.
            $doubted = self::unsure($words);
            $written = self::written(self::timed($line, self::split($heard), static fn (string $word): bool => in_array($word, $doubted, true)));
        }

        return [...$new, 'words' => $written];
    }

    /**
     * [$line] after its text was changed and its words no longer fit. [$words]: those it had; what was not sure among them, and
     * what is new, has a mark.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    public static function markedAgain(array $line, mixed $words): array
    {
        $words = self::words($words);
        $sure = array_diff(array_column($words, 'text'), self::unsure($words));

        return [...$line, 'words' => isset($line['flag']) ? self::oneMark($line)
            : self::timed($line, self::split((string) $line['text']), static fn (string $word): bool => ! in_array($word, $sure, true))];
    }

    /**
     * [$line] after the rules of the vocabulary (TextReplacements). The words that they left are as they were; what a rule wrote
     * stands for words that were read from Hindi letters, so it has a mark, unless it was among the sure ones of [$before].
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    public static function afterRules(array $line, mixed $before): array
    {
        if (! isset($line['words']) || isset($line['flag'])) {
            return self::markedAgain($line, $before);
        }
        $before = self::words($before);
        $sure = array_diff(array_column($before, 'text'), self::unsure($before));

        return [...$line, 'words' => array_map(static fn (array $word): array => ! isset($word[ReplacedWords::TYPED]) || in_array($word['text'], $sure, true) ? $word
            : [...array_diff_key($word, [ReplacedWords::TYPED => true, ReplacedWords::RULE => true]), 'confidence' => ShortNoteCheck::UNSURE_CONFIDENCE], self::words($line['words']))];
    }

    /**
     * The whole line as one unsure piece; what is a mark itself ("[unclear]"), or a sign of one, stays outside, between two.
     *
     * @param  array<string, mixed>  $line
     * @return list<array<string, mixed>>
     */
    private static function oneMark(array $line): array
    {
        $text = trim((string) $line['text']);
        $pieces = preg_split('/\s*(\[[^\[\]]*\][^\s\p{L}\p{N}\[\]|]*|[\[\]|])\s*/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$text];

        return self::timed($line, $pieces, static fn (string $piece): bool => strpbrk($piece, '[]|') === false);
    }

    /**
     * [$texts] as words of [$line], each with the time of the line; those that are [$unsure] have a mark.
     *
     * @param  array<string, mixed>  $line
     * @param  list<string>  $texts
     * @param  Closure(string): bool  $unsure
     * @return list<array<string, mixed>>
     */
    private static function timed(array $line, array $texts, Closure $unsure): array
    {
        return array_map(static fn (string $text): array => (new Word($text, (int) ($line['start_ms'] ?? 0), (int) ($line['end_ms'] ?? 0),
            $unsure($text) ? ShortNoteCheck::UNSURE_CONFIDENCE : null))->toArray(), $texts);
    }

    /**
     * [$words] in Urdu letters: unsure when more than a full stop of theirs was Hindi, otherwise as sure as the engine was.
     *
     * @param  list<array<string, mixed>>  $words
     * @return list<array<string, mixed>>
     */
    private static function written(array $words): array
    {
        // All at once, as the text of the line is: some are written by the words beside them ("नो बजे", "नो प्रॉब्लम").
        $texts = explode("\n", HindiLetters::inUrdu(implode("\n", str_replace("\n", ' ', array_column($words, 'text')))));
        $out = [];
        foreach ($words as $at => $word) {
            $text = $texts[$at];
            if ($text === '') {
                continue; // a sign that Urdu does not write
            }
            if (HindiLetters::inWords($word['text'])) {
                $word['confidence'] = min((float) ($word['confidence'] ?? 1), ShortNoteCheck::UNSURE_CONFIDENCE);
            }
            $out[] = [...$word, 'text' => $text];
        }

        return $out;
    }

    /**
     * Whether [$words] are all that [$text] says, in its order: only then do their marks stand where they belong.
     *
     * @param  list<array<string, mixed>>  $words
     */
    private static function spell(array $words, string $text): bool
    {
        $says = static fn (string $between): bool => preg_match('/[\p{L}\p{N}]/u', $between) === 1;
        $at = 0;
        foreach ($words as $word) {
            $found = strpos($text, $word['text'], $at);
            if ($found === false || $says(substr($text, $at, $found - $at))) {
                return false;
            }
            $at = $found + strlen($word['text']);
        }

        return ! $says(substr($text, $at));
    }

    /**
     * What the engine itself was not sure of.
     *
     * @param  list<array<string, mixed>>  $words
     * @return list<string>
     */
    private static function unsure(array $words): array
    {
        return array_column(array_filter($words, static fn (array $word): bool => Word::isUncertain($word['confidence'] ?? null)), 'text');
    }

    /** @return list<string> */
    private static function split(string $text): array
    {
        return preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @return list<array<string, mixed>> those of a stored line that have a text */
    private static function words(mixed $words): array
    {
        return array_values(array_filter((array) $words, static fn (mixed $word): bool => is_array($word) && is_string($word['text'] ?? null)));
    }
}

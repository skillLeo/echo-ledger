<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SettingsRepository;

/**
 * Unsure words in copied and exported text (since v1.3, plan A4; pure apart from [settings]). On screen an unsure word
 * is underlined; in text it becomes "[?word]" (or "word(?)", or stays plain, console setting `unsure.style`), and
 * inaudible audio stays "[unclear]". A word is unsure when the engine scored it below `unsure.threshold`. The views
 * (Roman Urdu, اردو, English) are made from the marked text, so they carry the same markers.
 */
final class UnsureMarkers
{
    public const STYLES = ['brackets', 'suffix', 'off'];

    /** "[?word]" as the views and the marked text store it. */
    public const PATTERN = '/\[\?([^\]]+)\]/u';

    /**
     * @return array{style: string, threshold: float, note: bool} the console's choices
     */
    public static function settings(?SettingsRepository $settings = null): array
    {
        $settings ??= app(SettingsRepository::class);
        $style = $settings->get('unsure.style', 'brackets');
        $threshold = $settings->get('unsure.threshold', 0.5);

        return [
            'style' => in_array($style, self::STYLES, true) ? $style : 'brackets',
            'threshold' => is_numeric($threshold) ? max(0.0, min(1.0, (float) $threshold)) : 0.5,
            'note' => (bool) $settings->get('unsure.note', true),
        ];
    }

    /**
     * A segment's text with its unsure words marked "[?word]": from the words the engine scored (an edited line has
     * none and is returned as it is).
     *
     * @param  array<string, mixed>  $segment
     */
    public static function mark(array $segment, float $threshold): string
    {
        $line = trim((string) ($segment['text'] ?? ''));
        $words = is_array($segment['words'] ?? null) ? $segment['words'] : [];
        // The line's own text is kept exactly (punctuation, words the engine gave no timing for); each unsure word is
        // found in order from where the previous word ended and wrapped there.
        $out = '';
        $at = 0;
        foreach ($words as $word) {
            $text = trim((string) ($word['text'] ?? $word['word'] ?? ''));
            $pos = $text === '' ? false : mb_strpos($line, $text, $at);
            if ($pos === false) {
                continue;
            }
            $confidence = $word['confidence'] ?? null;
            $unsure = is_numeric($confidence) && (float) $confidence < $threshold && ! str_starts_with($text, '[');
            $out .= mb_substr($line, $at, $pos - $at).($unsure ? '[?'.$text.']' : $text);
            $at = $pos + mb_strlen($text);
        }

        return $out.mb_substr($line, $at);
    }

    /**
     * The text the views are made from (since v1.5, Phase 1C): as [mark], and an unsure word a second engine heard
     * otherwise carries that version too, "[?أفحم|أفهم]", or "[?أفحم|probably أفهم]" when a third engine agreed with
     * it. The views never keep the alternative: they write "[?word]" and list the pair as misheard.
     *
     * @param  array<string, mixed>  $segment
     */
    public static function markForViews(array $segment, float $threshold): string
    {
        $line = trim((string) ($segment['text'] ?? ''));
        $words = is_array($segment['words'] ?? null) ? $segment['words'] : [];
        $out = '';
        $at = 0;
        foreach ($words as $word) {
            $text = trim((string) ($word['text'] ?? $word['word'] ?? ''));
            $pos = $text === '' ? false : mb_strpos($line, $text, $at);
            if ($pos === false) {
                continue;
            }
            $confidence = $word['confidence'] ?? null;
            $unsure = is_numeric($confidence) && (float) $confidence < $threshold && ! str_starts_with($text, '[');
            $alt = is_string($word['probably'] ?? null) ? 'probably '.trim($word['probably']) : (is_string($word['alt'] ?? null) ? trim($word['alt']) : '');
            $marked = $unsure ? '[?'.$text.($alt !== '' && $alt !== 'probably ' && trim($alt) !== $text ? '|'.$alt : '').']' : $text;
            $out .= mb_substr($line, $at, $pos - $at).$marked;
            $at = $pos + mb_strlen($text);
        }

        return $out.mb_substr($line, $at);
    }

    /** "[?word]" in the chosen style: kept, "word(?)", or plain. */
    public static function restyle(string $text, string $style): string
    {
        return match ($style) {
            'suffix' => (string) preg_replace(self::PATTERN, '$1(?)', $text),
            'off' => (string) preg_replace(self::PATTERN, '$1', $text),
            default => $text,
        };
    }

    /**
     * [$text] as a row shows it: at most [$width] wide, with "…" where it is cut. A mark that the cut goes through keeps
     * its end ("[?five thou…]"): without it nobody could tell which words are not sure.
     */
    public static function cut(string $text, int $width): string
    {
        $cut = mb_strimwidth($text, 0, $width, '…');

        return $cut === $text || self::closed($cut) === $cut ? $cut : self::closed(mb_strimwidth($text, 0, $width - 1, '…'));
    }

    /** The start of a text, with the end of a mark that goes on behind it, on its line; one of which no word is left is left out. */
    public static function closed(string $start): string
    {
        $start = preg_replace('/\[\??(?=…?$)/u', '', $start) ?? $start;

        return preg_match('/\[[^\[\]\n]*$/u', $start) === 1 ? rtrim($start).']' : $start;
    }

    /** Whether the text has a marker the note line explains. */
    public static function hasMarkers(string $text): bool
    {
        return preg_match(self::PATTERN, $text) === 1 || str_contains($text, '[unclear') || str_contains($text, '(?)');
    }

    /** The first line of "Copy for AI" (and of exports when the note is on), in the chosen style. */
    public static function note(string $style): string
    {
        $word = $style === 'suffix' ? 'word(?)' : '[?word]';

        return "Note: {$word} = the transcription is unsure about this word; [unclear] = inaudible audio.";
    }
}

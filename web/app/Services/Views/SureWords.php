<?php

declare(strict_types=1);

namespace App\Services\Views;

use App\Models\Transcript;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\NoteCheck;
use App\Services\Madad\KeyFacts\Reader;
use App\Services\Madad\KeyFacts\Token;
use App\Stt\HindiLines;
use App\Stt\ScriptCheck;
use App\Support\HindiLetters;
use App\Support\UnsureMarkers;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The words of a call for a place that has no room for a mark: a title, a notice, a file name, an email's subject, a
 * widget. A page can show "Check amount" beside a number that is not clear; here the number would stand alone and look
 * right. So a line of a view that has something to check is left out, and so is a line with a number the engine was not
 * sure of, whole: half a line could turn "not 15,000" into "15,000". So is one that came in Hindi letters, for its names,
 * days and "not" are only a guess. The other lines come without their markers.
 */
final class SureWords
{
    /** The language each view is written in, as the key facts reader names it. */
    private const LANGUAGE = ['roman' => 'ur-Latn', 'english' => 'en', 'urdu' => 'ur'];

    /**
     * The sure lines of [$final], as they were said or in [$view]; none while that view is not made.
     *
     * @return list<string>
     */
    public static function of(Transcript $final, ?string $view = null): array
    {
        $language = $final->language === null ? null : TranscriptViews::sourceLanguage($final);
        $segments = $final->segments ?? [];
        $lines = $check = [];
        if ($view !== null) {
            $views = app(TranscriptViews::class);
            $lines = $views->textsFor($final, $view) ?? [];
            $check = (array) (((array) $views->state($final)['check'])[$view] ?? []);
        } else {
            $threshold = UnsureMarkers::settings()['threshold'];
            $lines = $segments !== [] ? array_map(fn (array $s): string => UnsureMarkers::mark($s, $threshold), $segments) : [(string) $final->text];
        }
        $out = [];
        foreach ($lines as $i => $line) {
            $line = trim((string) $line);
            if ($line === '' || HindiLines::isUnsure((array) ($segments[$i] ?? [])) || ($check[$i] ?? []) !== [] || self::hasUnsureNumber($line, self::LANGUAGE[$view] ?? self::languageOf($line, $language), $view !== null || $language !== null)) {
                continue;
            }
            $line = self::withoutMarkers($line);
            if ($line !== '') {
                $out[] = $line;
            }
        }

        return $out;
    }

    /**
     * Whether every number of a short text made from [$lines] stands in them: what a model wrote can hold another one, and
     * "fifteen thousand" cut after its first word is fifteen. When the check itself breaks, a text with a digit fails it.
     *
     * @param  list<string>  $lines
     * @param  string|null  $language  of the lines
     * @param  string|null  $written  the language of the short text where it is known: "en", "roman_urdu", "ur" or "ar"
     */
    public static function keepsNumbers(string $short, array $lines, ?string $language, ?string $written = null): bool
    {
        try {
            $written ??= ScriptCheck::counts($short)['arabic'] > 0 ? ($language === 'ar' ? 'ar' : 'ur') : (in_array($language, ['en', 'ar'], true) ? 'en' : 'roman_urdu');

            return (new NoteCheck($lines, $language, $written))->doubts($short, array_keys($lines)) === [];
        } catch (Throwable $e) {
            self::notChecked($e);

            return preg_match('/\p{N}/u', $short) === 0;
        }
    }

    /** [$line] as it reads, without the signs of a word the engine was not sure of. */
    public static function withoutMarkers(string $line): string
    {
        return trim((string) preg_replace(['/\[unclear(?::[^\]]*)?\]/u', UnsureMarkers::PATTERN, '/\s+/u'], [' ', '$1', ' '], TranscriptViews::withoutAlternatives($line)));
    }

    /**
     * Whether a line may prove a number of another text: none of its own numbers is unsure, and it has no sign to check.
     *
     * @param  string|null  $language  the call's; null: told by the line
     */
    public static function isSure(string $line, ?string $language): bool
    {
        return ! str_contains($line, SaidNumbers::VERIFY) && ! str_contains($line, SaidNumbers::VERIFY_URDU) && ! self::hasUnsureNumber($line, self::languageOf($line, $language), $language !== null);
    }

    /**
     * Whether a marker of [$line] stands on a number, or "[unclear]" right beside one ("[unclear] thousand"): what was
     * said there nobody knows. A mark that holds a number word has one, whatever stands beside it ("[?نو] پیج"), and one right
     * beside a hundred, a thousand or a lakh may hide the rest of that number ("[?so] lakh").
     *
     * @param  bool  $known  false: the call's language is not known, and [$language] only tells the letters
     */
    private static function hasUnsureNumber(string $line, string $language, bool $known): bool
    {
        if (preg_match_all('/\[(?:\?|unclear)[^\]]*\]/u', $line, $markers, PREG_OFFSET_CAPTURE) === 0) {
            return false;
        }
        try {
            preg_match_all(UnsureMarkers::PATTERN, $line, $marked);
            if (array_any($marked[1], fn (string $words): bool => self::holdsNumber($words, $line, $language, $known))) {
                return true;
            }
            // Spaces for the brackets: a number they stand in is read as one, and every character keeps its place.
            $plain = preg_replace_callback('/(\[\?|\[unclear:?)([^\]|]*)([^\]]*\])/u', fn (array $m): string => str_repeat(' ', strlen($m[1])).$m[2].str_repeat(' ', strlen($m[3])), $line) ?? $line;
            $languages = self::languagesOf($line, $line, $language, $known);
            if (array_any($languages, fn (string $l): bool => self::isBesideHundredOrMore($markers[0], $line, new Reader($plain, $l)))) {
                return true;
            }
            $facts = array_filter(array_merge(...array_map(fn (string $l): array => KeyFacts::read($plain, $l), $languages)), fn (Fact $f): bool => in_array($f->kind, KeyFacts::COUNT, true));
            foreach ($markers[0] as [$marker, $at]) {
                $from = mb_strlen(substr($line, 0, $at));
                $to = $from + mb_strlen($marker);
                foreach ($facts as $f) {
                    $between = $f->start >= $to ? mb_substr($line, $to, $f->start - $to) : mb_substr($line, $f->end, max(0, $from - $f->end));
                    if (($f->start < $to && $f->end > $from) || (str_starts_with($marker, '[unclear') && trim($between) === '')) {
                        return true;
                    }
                }
            }

            return false;
        } catch (Throwable $e) {
            self::notChecked($e);

            return true;
        }
    }

    /**
     * Whether the word right before or right behind one of [$markers] is a hundred, a thousand, a lakh, a crore or a million.
     *
     * @param  list<array{0: string, 1: int}>  $markers  with their place in [$line], in bytes
     * @param  Reader  $reader  of the line with spaces for the brackets
     */
    private static function isBesideHundredOrMore(array $markers, string $line, Reader $reader): bool
    {
        foreach ($markers as [$marker, $at]) {
            $from = mb_strlen(substr($line, 0, $at));
            $to = $from + mb_strlen($marker);
            $before = array_find_key(array_reverse($reader->toks, true), fn (Token $t): bool => $t->end <= $from);
            $behind = array_find_key($reader->toks, fn (Token $t): bool => $t->start >= $to);
            if (($before !== null && $reader->isHundredOrMore($before)) || ($behind !== null && $reader->isHundredOrMore($behind))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether [$words] of [$line] hold a digit or a number word, also one that is often no number ("نو", "دو", "do"): when a
     * text is checked against its line, such a word proves a number too.
     */
    private static function holdsNumber(string $words, string $line, string $language, bool $known): bool
    {
        if (preg_match('/\p{N}/u', $words) === 1) {
            return true;
        }
        $words = HindiLetters::inUrdu($words);

        return array_any(self::languagesOf($words, $line, $language, $known),
            fn (string $l): bool => array_any(array_merge(...(new Reader($words, $l))->factsAndWeak()), fn (Fact $f): bool => in_array($f->kind, KeyFacts::COUNT, true)));
    }

    /**
     * Every language that [$words] of [$line] may be read in when a text is checked against the line. The letters tell it: an
     * Arabic or an Urdu number is said in a call noted as English too.
     *
     * @return list<string>
     */
    private static function languagesOf(string $words, string $line, string $language, bool $known): array
    {
        return match (true) {
            ScriptCheck::counts($words)['arabic'] > 0 => ['ur', 'ar'],
            // In an English line "so" and "do" are no hundred and no two.
            $known && ($language === 'ar' || ($language === 'en' && KeyFacts::guessLang($line) === 'en')) => ['en'],
            default => ['ur-Latn', 'en'],
        };
    }

    private static function languageOf(string $line, ?string $language): string
    {
        if (ScriptCheck::counts($line)['arabic'] > 0) {
            return $language === 'ar' ? 'ar' : 'ur';
        }

        return $language === 'ur' ? 'ur-Latn' : 'en';
    }

    /** Only what failed: the message could hold words of the call. */
    private static function notChecked(Throwable $e): void
    {
        Log::warning('The numbers of a short text were not checked', ['error' => $e::class]);
    }
}

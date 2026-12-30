<?php

declare(strict_types=1);

namespace App\Services\Views;

use App\Models\Transcript;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\NoteCheck;
use App\Services\Madad\KeyFacts\Reader;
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
     * behind a number, or before a hundred, a thousand or a lakh, may hide the rest of it ("twenty [?fife]", "[?so] lakh").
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
            $places = self::placesOf($markers[0], $line);
            // A text is checked against the line without the words of "[unclear: …]", so it is read without them too.
            $heard = preg_replace_callback('/\[unclear[^\]]*\]/u', fn (array $m): string => str_repeat(' ', mb_strlen($m[0])), $line) ?? $line;
            foreach (array_unique([self::withoutBrackets($line), self::withoutBrackets($heard)]) as $plain) {
                foreach (self::languagesOf($line, $line, $language, $known) as $l) {
                    $reader = new Reader($plain, $l);
                    if (self::isBesideNumber($places, $reader) || self::isInNumber($places, $reader, $line)) {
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

    /** Spaces for the brackets of a marker: a number they stand in is read as one, and every character keeps its place. */
    private static function withoutBrackets(string $line): string
    {
        return preg_replace_callback('/(\[\?|\[unclear:?)([^\]|]*)([^\]]*\])/u', fn (array $m): string => str_repeat(' ', mb_strlen($m[1])).$m[2].str_repeat(' ', mb_strlen($m[3])), $line) ?? $line;
    }

    /**
     * Each marker with its place in [$line] in characters, from the first to the last.
     *
     * @param  list<array{0: string, 1: int}>  $markers  with their place in bytes
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private static function placesOf(array $markers, string $line): array
    {
        $places = [];
        $byte = $char = 0;
        foreach ($markers as [$marker, $at]) {
            $from = $char + mb_strlen(substr($line, $byte, $at - $byte));
            $char = $from + mb_strlen($marker);
            $byte = $at + strlen($marker);
            $places[] = [$marker, $from, $char];
        }

        return $places;
    }

    /**
     * Whether a marker stands in a number of the line, or "[unclear]" right beside one.
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $places
     */
    private static function isInNumber(array $places, Reader $reader, string $line): bool
    {
        $facts = array_filter($reader->facts(), fn (Fact $f): bool => in_array($f->kind, KeyFacts::COUNT, true));
        foreach ($places as [$marker, $from, $to]) {
            $unclear = str_starts_with($marker, '[unclear');
            foreach ($facts as $f) {
                if ($f->start < $to && $f->end > $from) {
                    return true;
                }
                if ($unclear && trim($f->start >= $to ? mb_substr($line, $to, $f->start - $to) : mb_substr($line, $f->end, max(0, $from - $f->end))) === '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a marker stands right behind a number, or right before a hundred, a thousand, a lakh, a crore or a million:
     * its word may be the rest of that number. "About" before "five thousand" is none.
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $places
     */
    private static function isBesideNumber(array $places, Reader $reader): bool
    {
        $all = count($reader->toks);
        $before = $behind = 0;
        foreach ($places as [, $from, $to]) {
            while ($before < $all && $reader->toks[$before]->end <= $from) {
                $before++;
            }
            while ($behind < $all && $reader->toks[$behind]->start < $to) {
                $behind++;
            }
            if ($reader->isNumberWord(self::pastJoiningWords($reader, $before - 1, -1)) || $reader->isHundredOrMore(self::pastJoiningWords($reader, $behind, 1))) {
                return true;
            }
        }

        return false;
    }

    /** The word at [$i], or the next one in the direction of [$step] past up to two that only join or fill a pause: "five and a [?haf]", "five uh [?sicks]". Signs that nobody sees and a stretched line (ـ) are no word. */
    private static function pastJoiningWords(Reader $reader, int $i, int $step): int
    {
        $seen = function (int $i) use ($reader, $step): int {
            while (isset($reader->toks[$i]) && preg_match('/^[\x{061C}\x{0640}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}\x{00AD}]+$/u', $reader->toks[$i]->text) === 1) {
                $i += $step;
            }

            return $i;
        };
        $i = $seen($i);
        for ($passed = 0; $passed < 2 && $reader->isJoiningWord($i); $passed++) {
            $i = $seen($i + $step);
        }

        return $i;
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
     * Arabic or an Urdu number is said in a call noted as English too, and a line with both kinds is read in the languages of both.
     *
     * @return list<string>
     */
    private static function languagesOf(string $words, string $line, string $language, bool $known): array
    {
        $letters = ScriptCheck::counts($words);
        $arabic = $letters['arabic'] > 0 ? ['ur', 'ar'] : [];
        if ($arabic !== [] && $letters['latin'] === 0) {
            return $arabic;
        }
        // In an English line "so" and "do" are no hundred and no two.
        $english = $known && ScriptCheck::counts($line)['arabic'] === 0 && ($language === 'ar' || ($language === 'en' && KeyFacts::guessLang($line) === 'en'));

        return [...$arabic, ...($english ? ['en'] : ['ur-Latn', 'en'])];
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

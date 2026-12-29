<?php

declare(strict_types=1);

namespace App\Stt;

/**
 * The language of one side of a recording on Auto, decided over the whole side instead of chunk by chunk (since v1.3,
 * pure, unit-tested). Whisper detects a language per request from its first 30 s, so a mixed Urdu/English call comes
 * back as some chunks "en" (the Urdu translated or lost) and some "ur".
 *
 * - Meaningful Urdu anywhere on the side (a chunk heard as Urdu with a few words, Urdu letters, or Roman Urdu words such
 *   as "kya", "nahi", "theek") makes the side Urdu: Urdu always includes English words. Arabic works the same way.
 * - English is kept only where it is confidently pure: a side with no Urdu or Arabic at all, or one chunk of at least
 *   [MIN_ENGLISH_SECONDS] heard as English with no Urdu or Arabic in it. Nothing is ever forced to English.
 * - A side that goes on in another language keeps both: chunks in a row heard in one other language, as long together, stay
 *   as they were heard. In a talk most chunks are short, so one alone would never be long enough.
 */
final class ChannelLanguage
{
    /** A chunk heard as English is kept as English on an Urdu side only from this long, and so is a stretch in another language. */
    public const MIN_ENGLISH_SECONDS = 60.0;

    /** Fewer words than this in a chunk heard as Urdu or Arabic is not enough to call the side so (Whisper guesses). */
    private const MIN_WORDS = 3;

    /** A language with this share of all words of a recording is no mistake of the engine (as UrduExpected, ScriptCheck). */
    private const FAIR_SHARE = 0.2;

    /**
     * So many words of Urdu or Arabic that stand together are none either, however long the recording is. Measured on 29
     * December 2026: in 175 minutes in one language Soniox named no word in a wrong one of these. Another language gets no
     * such pass: in 90 of those minutes, all English, it took 15 words for French or Korean.
     */
    private const MANY_WORDS = 5;

    /**
     * Roman Urdu words that are not English words: how Whisper writes Urdu when it believes it hears English. Kept to
     * words with no English meaning ("to", "me", "main" and "par" are left out).
     */
    private const ROMAN_URDU = [
        'hai', 'hain', 'nahi', 'nahin', 'nai', 'kya', 'kyun', 'kyon', 'kaise', 'kaisa', 'kaisi', 'theek', 'thik', 'acha',
        'achha', 'accha', 'haan', 'han', 'ji', 'jee', 'yaar', 'bhai', 'abhi', 'aap', 'apna', 'apni', 'mujhe', 'mujhay',
        'tumhe', 'tum', 'hum', 'raha', 'rahi', 'rahe', 'karo', 'karna', 'karte', 'kar', 'gaya', 'gayi', 'wala', 'wali',
        'bohat', 'bahut', 'kuch', 'matlab', 'lekin', 'phir', 'tha', 'thi', 'hoon', 'hun', 'mera', 'meri', 'tera', 'teri',
        'kab', 'kahan', 'yahan', 'wahan', 'bilkul', 'shukriya', 'inshallah', 'chalo', 'dekho', 'suno', 'batao', 'bata',
    ];

    /** The Arabic greeting and its answer, without signs (see [isGreeting]). */
    private const GREETING = ['السلام', 'والسلام', 'سلام', 'عليكم', 'وعليكم', 'رحمه', 'ورحمه', 'الله', 'بركاته', 'وبركاته'];

    /** Distinct Roman Urdu words a chunk needs to count as Urdu. */
    private const MIN_ROMAN_URDU = 2;

    /**
     * The side's language: 'ur', 'ar', the one language every chunk agreed on, or null (nothing heard).
     *
     * @param  list<array{language: ?string, text: string, seconds: float}>  $chunks  what each chunk was heard as on Auto
     */
    public static function decide(array $chunks): ?string
    {
        $weight = ['ur' => 0, 'ar' => 0];
        $heard = [];
        foreach ($chunks as $chunk) {
            $evidence = self::evidence($chunk);
            if ($evidence !== null) {
                $weight[$evidence] += max(1, self::words($chunk['text']));
            }
            if ($chunk['language'] !== null && trim($chunk['text']) !== '') {
                $heard[$chunk['language']] = ($heard[$chunk['language']] ?? 0) + self::words($chunk['text']);
            }
        }
        if ($weight['ur'] > 0 || $weight['ar'] > 0) {
            return $weight['ar'] > $weight['ur'] ? 'ar' : 'ur';
        }
        arsort($heard);

        return array_key_first($heard);
    }

    /**
     * The language of a recording whose engine names one for every word (Soniox), from all its lines, both sides together.
     * Urdu or Arabic beside English is Urdu or Arabic: English's own engine would lose those words, while English inside
     * Urdu loses nothing. But a few words can be a mistake of the engine, so Urdu or Arabic is there only when it is
     * [FAIR_SHARE] of all words (short answers too), or [MANY_WORDS] that stand together; another language only when those
     * that stand together are [FAIR_SHARE]. A short side never counts by its own share: three words of a client do not
     * outweigh an hour of the other side.
     *
     * First a language Auto may not pick (the recording is asked again in the fallback) when it is there with more words than
     * Urdu, unless Arabic is there too, which the fallback would lose; then Urdu or Arabic; then what most words are in. A
     * call that is mostly in another language Auto may pick (French, when the settings allow it) stays in that one.
     *
     * @param  list<list<string>>  $lines  per line the language of each word (ours, or the engine's own name)
     * @param  list<string>  $allowed  what Auto may pick
     */
    public static function overLines(array $lines, array $allowed): ?string
    {
        $all = $together = [];
        foreach ($lines as $words) {
            foreach ($words as $language) {
                $all[$language] = ($all[$language] ?? 0) + 1;
            }
            foreach (self::standTogether($words) as $language => $n) {
                $together[$language] = ($together[$language] ?? 0) + $n;
            }
        }
        arsort($all);
        $most = array_key_first($all);
        if ($most !== null && in_array($most, $allowed, true) && ! in_array($most, ['en', 'ur', 'ar'], true)) {
            return $most;
        }
        $fair = array_sum($all) * self::FAIR_SHARE;
        $ours = array_filter(array_intersect_key($all, ['ur' => 0, 'ar' => 0]),
            fn (int $n, string $language): bool => $n >= max(self::MIN_WORDS, $fair) || ($together[$language] ?? 0) >= min(self::MANY_WORDS, $fair), ARRAY_FILTER_USE_BOTH);
        $other = array_filter(array_diff_key($together, array_flip($allowed), ['ur' => 0, 'ar' => 0]), fn (int $n): bool => $n >= $fair);
        arsort($ours);
        arsort($other);
        if ($other !== [] && ! isset($ours['ar']) && max($other) > array_sum($ours)) {
            return array_key_first($other);
        }
        if ($ours !== []) {
            return array_key_first($ours);
        }

        return $most;
    }

    /**
     * The words of one line that prove a language: all of the one most of the line is in, and of another one those that
     * follow each other, both from [MIN_WORDS] on. A line ends only at a pause, so a whole sentence can stand inside one.
     *
     * @param  list<string>  $words  the language of each
     * @return array<string, int>
     */
    private static function standTogether(array $words): array
    {
        if (count($words) < self::MIN_WORDS) {
            return [];
        }
        $counts = array_count_values($words);
        arsort($counts);
        $most = array_key_first($counts);
        $proof = [$most => $counts[$most]];
        $row = 0;
        foreach ($words as $i => $language) {
            $row = $i > 0 && $language === $words[$i - 1] ? $row + 1 : 1;
            if ($language !== $most && $row >= self::MIN_WORDS) {
                $proof[$language] = ($proof[$language] ?? 0) + ($row === self::MIN_WORDS ? self::MIN_WORDS : 1);
            }
        }

        return $proof;
    }

    /**
     * The chunks of a side on Auto that must be run again, each with the language for it: on an Urdu or Arabic side every
     * one heard otherwise, except a long, pure English one and those of a stretch in another language.
     *
     * @param  array<int, array{language: ?string, text: string, seconds: float}>  $chunks  by their number on the side; one
     *                                                                                      that is missing was not on Auto
     * @return array<int, string>
     */
    public static function reruns(?string $side, array $chunks): array
    {
        $stays = self::stretches($side, $chunks);

        return array_filter(array_map(fn (array $chunk): ?string => self::rerunAs($side, $chunk), array_diff_key($chunks, $stays)));
    }

    /**
     * The chunks in a stretch of a language that is not the side's: at least two in a row, [MIN_ENGLISH_SECONDS] together.
     * Two, because Whisper names Urdu Arabic at times, and each chunk is heard anew. One of a word or two (an "Okay", an
     * empty one) does not end a stretch and does not count for it: between two others of it, it stays with them.
     *
     * @param  array<int, array{language: ?string, text: string, seconds: float}>  $chunks
     * @return array<int, true>
     */
    private static function stretches(?string $side, array $chunks): array
    {
        $stays = $stretch = $between = [];
        [$in, $long, $seconds, $last] = [null, 0, 0.0, null];
        foreach ($chunks as $i => $chunk) {
            if ($last !== null && $i !== $last + 1) {
                $in = null; // The person marked what lies between: a stretch does not go over it.
            }
            $last = $i;
            $shown = self::evidence($chunk);
            if ($shown === null && self::words($chunk['text']) < self::MIN_WORDS) {
                $between[] = $i;

                continue;
            }
            // Heard in one language and written in another is no stretch of either.
            $own = in_array($chunk['language'], ['en', 'ur', 'ar'], true) && ($shown ?? 'en') === $chunk['language'] ? $chunk['language'] : null;
            if ($own === null || $own !== $in) {
                [$in, $stretch, $between, $long, $seconds] = [$own, [], [], 0, 0.0];
            }
            array_push($stretch, ...$between, ...[$i]);
            $between = [];
            $long++;
            $seconds += $chunk['seconds'];
            if ($own !== null && $own !== $side && $long >= 2 && $seconds >= self::MIN_ENGLISH_SECONDS) {
                $stays += array_fill_keys($stretch, true);
            }
        }

        return $stays;
    }

    /**
     * The language [$chunk] must be run again in on a side that is [$side], or null when it may stay as heard: on an
     * Urdu or Arabic side every chunk heard otherwise, except a long, confidently pure English one.
     *
     * @param  array{language: ?string, text: string, seconds: float}  $chunk
     */
    public static function rerunAs(?string $side, array $chunk): ?string
    {
        if (! in_array($side, ['ur', 'ar'], true) || $chunk['language'] === $side || trim($chunk['text']) === '') {
            return null;
        }
        if ($chunk['language'] === 'en' && $chunk['seconds'] >= self::MIN_ENGLISH_SECONDS && self::evidence($chunk) === null) {
            return null;
        }

        return $side;
    }

    /**
     * What a chunk shows of Urdu or Arabic: 'ur', 'ar' or null.
     *
     * @param  array{language: ?string, text: string, seconds: float}  $chunk
     */
    public static function evidence(array $chunk): ?string
    {
        $text = $chunk['text'];
        $counts = ScriptCheck::counts($text);
        $letters = max(1, array_sum($counts));
        $words = self::words($text);
        // Whisper names Urdu speech Arabic (or Persian) at times: letters only Urdu uses settle it.
        $arabic = $chunk['language'] === 'ar' && ! self::hasUrduLetters($text) ? 'ar' : 'ur';
        // Heard as Urdu or Arabic with a few words: Whisper's language, trusted.
        if (in_array($chunk['language'], ['ur', 'ar'], true) && $words >= self::MIN_WORDS) {
            return $chunk['language'] === 'ur' ? 'ur' : $arabic;
        }
        // Arabic-script letters (or Hindi letters, which is Urdu written wrong) in a fair share of the text.
        if (($counts['arabic'] + $counts['devanagari']) / $letters >= 0.2 && $words >= self::MIN_WORDS) {
            return $counts['arabic'] > 0 ? $arabic : 'ur';
        }

        return self::romanUrduWords($text) >= self::MIN_ROMAN_URDU ? 'ur' : null;
    }

    /** Whether [$word] belongs to the Arabic greeting: it is said in calls of every language, so it proves none. */
    public static function isGreeting(string $word): bool
    {
        // Without vowel signs and commas, and with the Arabic letters where Urdu writes its own.
        $bare = strtr((string) preg_replace('/[^\p{L}]/u', '', $word), ['ی' => 'ي', 'ک' => 'ك', 'ہ' => 'ه', 'ۃ' => 'ه', 'ة' => 'ه']);

        return in_array($bare, self::GREETING, true);
    }

    /** Two or more letters Urdu writes and Arabic does not (ٹ ڈ ڑ ں ے ہ ھ). */
    public static function hasUrduLetters(string $text): bool
    {
        return preg_match_all('/[\x{0679}\x{0688}\x{0691}\x{06BA}\x{06D2}\x{06C1}\x{06BE}]/u', $text) >= 2;
    }

    /**
     * Whether a finished transcript has Urdu (or Arabic) in it, so "English only" would make the engine translate it:
     * its language, or its text (Urdu letters, Roman Urdu words).
     */
    public static function hasUrdu(?string $language, string $text): bool
    {
        if (in_array(LanguageChoice::fromDetected($language), ['ur', 'ar'], true)) {
            return true;
        }

        return self::evidence(['language' => null, 'text' => mb_substr($text, 0, 4000), 'seconds' => 0.0]) !== null;
    }

    /** Distinct Roman Urdu words in [$text]. */
    public static function romanUrduWords(string $text): int
    {
        $tokens = preg_split('/[^a-z]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return count(array_intersect(array_unique($tokens), self::ROMAN_URDU));
    }

    private static function words(string $text): int
    {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }
}

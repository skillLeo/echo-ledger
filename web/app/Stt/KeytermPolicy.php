<?php

declare(strict_types=1);

namespace App\Stt;

use App\Services\NumberChecks;
use App\Stt\Data\ProviderCapabilities;
use App\Support\UrduText;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keyterm hygiene shared by every provider (limits from docs/research/stt-*.md):
 * trim, collapse whitespace, strip characters ElevenLabs rejects, case-insensitive dedupe, then per-provider caps.
 */
final class KeytermPolicy
{
    /** Admin-side hard limits (DB column is 100 chars; every provider accepts ≤ 50 in batch). */
    public const MAX_CHARS = 50;

    public const MAX_WORDS = 5;

    /** What makes a word a number: a digit of any script (½, ² and Ⅷ too), a percent sign or a currency sign. */
    private const OF_NUMBERS = '\p{N}%٪‰％﹪\p{Sc}';

    /** What a word is made of. Everything else, a space as well as a hyphen, a slash, a comma or a dot, stands between two. */
    private const OF_WORDS = "\\p{L}\\p{M}'’".self::OF_NUMBERS;

    /** Signs without a width. They stand inside a word and in place of a space (جمعہ\u{200C}کو): a term with one is read both ways. */
    private const GAPS = '/[\x{200b}-\x{200f}\x{061c}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u';

    /**
     * Words that name a currency and nothing else, and the three-letter codes of the ones people deal in. Letters that also
     * mean something else (CAD, QR, BD, US, TRY) and pounds, which are a weight too, are not here: they are sent as before.
     */
    private const CURRENCIES = [
        'riyal', 'riyals', 'rial', 'rials', 'dirham', 'dirhams', 'dhs', 'dinar', 'dinars', 'rupee', 'rupees', 'rupay', 'rupaye', 'rupiya',
        'dollar', 'dollars', 'euro', 'euros', 'yen', 'yuan', 'franc', 'francs', 'fils', 'halala', 'halalas', 'paisa', 'paise',
        'sar', 'aed', 'qar', 'omr', 'bhd', 'kwd', 'jod', 'egp', 'pkr', 'inr', 'usd', 'eur', 'gbp', 'aud', 'sgd', 'hkd', 'chf', 'cny', 'jpy',
        'ريال', 'ريالا', 'ريالات', 'درهم', 'درهما', 'دراهم', 'درہم', 'دينار', 'دينارا', 'دنانير', 'جنيه', 'جنيها', 'هللة', 'دولار', 'دولارا', 'يورو',
        'روبية', 'روپے', 'روپیہ', 'روپیے', 'پیسے', 'پیسہ', 'ڈالر',
    ];

    /**
     * Whose currency it is: "Saudi riyals", "ريال سعودي". Alone they are no currency, and are sent. Each stands in the shared table
     * too (`hint_words.no_name`): of "5,000 Omani rials" no "Omani" is left.
     */
    private const WHOSE = [
        'saudi', 'qatari', 'omani', 'emirati', 'uae', 'kuwaiti', 'bahraini', 'jordanian', 'iraqi', 'yemeni', 'iranian', 'egyptian', 'pakistani', 'indian',
        'us', 'american', 'canadian', 'australian', 'swiss', 'chinese', 'japanese', 'and', 'or',
        'سعودي', 'قطري', 'عماني', 'إماراتي', 'كويتي', 'بحريني', 'أردني', 'عراقي', 'يمني', 'إيراني', 'مصري', 'باكستاني', 'هندي', 'أمريكي', 'پاکستانی', 'امریکی',
    ];

    /** Whether the word lists were missing or broken when terms were last looked at. */
    private static bool $listsAreBroken = false;

    /**
     * @param  iterable<mixed>  $terms
     * @return list<string>
     */
    public static function sanitize(iterable $terms): array
    {
        $seen = [];
        $out = [];
        foreach ($terms as $term) {
            $clean = trim((string) preg_replace('/\s+/u', ' ', str_replace(['<', '>', '{', '}', '[', ']', '\\'], '', (string) $term)));
            if ($clean === '') {
                continue;
            }
            $key = mb_strtolower($clean);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $clean;
        }

        return $out;
    }

    /**
     * The terms an engine may be given: cleaned as sanitize() does, and no number, day, month or price among them. An engine
     * leans toward the words it is given, so any of these could decide what was "heard". From a term with one the name goes
     * alone ("Omar 0500000000" as "Omar", "Studio 54" as "Studio", "Budget five thousand" as "Budget", "April Johnson" as
     * "Johnson"); a term without a name does not go at all ("SAR 4,000", "15%", "Q3", "پانچ ہزار", "Monday", "half price"), and
     * neither does a name whose only word has a digit ("10Pearls") or is such a word ("June"). Only what is sent: the
     * vocabulary people wrote stays stored as they wrote it (sanitize()). While the word lists are missing or broken no term
     * goes at all (listsAreBroken()).
     *
     * @param  iterable<mixed>  $terms
     * @return list<string>
     */
    public static function forEngines(iterable $terms): array
    {
        return self::names(self::sanitize($terms)) ?? [];
    }

    /**
     * What an engine is sent of [$terms]: without numbers, days, months and prices (forEngines()) while the server's switch for
     * it is on (NumberChecks), as people wrote them while it is off. The switch is asked only when there is one to take out, and
     * says nothing about broken word lists: no term goes then.
     *
     * @param  iterable<mixed>  $terms
     * @param  bool  $noCurrencies  a term that is only a currency does not go either (ChangeSwitch::RIYALS)
     * @return list<string>
     */
    public static function toSend(iterable $terms, bool $noCurrencies = false): array
    {
        $written = self::sanitize($terms);
        if ($noCurrencies) {
            // The currencies once more after the numbers: "100 Saudi riyals" leaves "Saudi riyals".
            return self::withoutCurrencies(self::toSend(self::withoutCurrencies($written)));
        }
        $without = self::names($written);
        if ($without === null) {
            return [];
        }

        return $without === $written || NumberChecks::on() ? $without : $written;
    }

    /**
     * Whether the word lists were missing or broken when terms were last looked at. Nobody can tell a name from a day or a price
     * then, so no engine was given one: what is said is still written down, only without that help.
     */
    public static function listsAreBroken(): bool
    {
        return self::$listsAreBroken;
    }

    /**
     * The names in [$written], or null when nobody can tell (listsAreBroken()). The log says that once, and not in the words of
     * the exception: a term could stand in them.
     *
     * @param  list<string>  $written
     * @return list<string>|null
     */
    private static function names(array $written): ?array
    {
        if ($written === []) {
            return [];
        }
        try {
            $names = self::sanitize(array_map(self::cut(...), $written));
            self::$listsAreBroken = false;

            return $names;
        } catch (Throwable $e) {
            if (! self::$listsAreBroken) {
                Log::error('No engine is given a name: the word lists are missing or broken', ['error' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
            }
            self::$listsAreBroken = true;

            return null;
        }
    }

    /**
     * [$terms] without those that are only a currency. An engine that is given "riyals" writes riyals where rupees were said:
     * with six such words in the list, five of 132 prices got a wrong currency that were right without it (AssemblyAI 3.7, English).
     *
     * @param  list<string>  $terms
     * @return list<string>
     */
    public static function withoutCurrencies(array $terms): array
    {
        return array_values(array_filter($terms, fn (string $term): bool => ! self::isCurrency($term)));
    }

    /** Whether [$term] names a currency and nothing else ("riyals", "Saudi riyals", "SAR"); "Dinar Trading" is a name. */
    public static function isCurrency(string $term): bool
    {
        /** @var array{0: array<string, int>, 1: array<string, int>}|null $known */
        static $known = null;
        $known ??= [array_flip(array_map(UrduText::fold(...), self::CURRENCIES)), array_flip(array_map(UrduText::fold(...), self::WHOSE))];

        preg_match_all('/['.self::OF_WORDS.']+/u', UrduText::fold($term), $words);
        $currency = false;
        foreach ($words[0] as $word) {
            // Arabic writes "the" onto the word: "الدرهم" is "درهم".
            $bare = (string) preg_replace('/^ال/u', '', $word);
            $is = isset($known[0][$word]) || isset($known[0][$bare]);
            if (! $is && ! isset($known[1][$word]) && ! isset($known[1][$bare])) {
                return false;
            }
            $currency = $currency || $is;
        }

        return $currency;
    }

    /**
     * Whether [$term] has a number: a digit of any script, a percent or currency sign, or a number in words. A single small
     * one ("Khalid Three"), a day, a month or a price is none: forEngines() takes those out as well.
     */
    public static function carriesNumber(string $term): bool
    {
        return self::hasDigit($term) || array_any(array_unique([$term, self::spaced($term)]), HintNumbers::holds(...));
    }

    private static function hasDigit(string $term): bool
    {
        return preg_match('/['.self::OF_NUMBERS.']/u', $term) !== 0;
    }

    private static function spaced(string $term): string
    {
        return (string) preg_replace(self::GAPS, ' ', $term);
    }

    /**
     * What an engine may be given of [$term], as it is written and then once more with a space for every GAPS sign. What is left
     * is asked again until it stays: in "Monday.Abdul Ahad" the name loses its first half with the dot, and Ahad is Sunday.
     */
    private static function cut(string $term): string
    {
        $left = self::withoutNumbers($term);
        if ($left !== $term) {
            return self::cut($left);
        }
        $spaced = self::spaced($term);

        return $spaced === $term || self::withoutNumbers($spaced) === $spaced ? $term : self::cut($spaced);
    }

    /** [$term] without its numbers, days, months and prices; empty when no name is left. Any other term stays as it is. */
    private static function withoutNumbers(string $term): string
    {
        // Numbers in words first: "half past 3" and "5 thousand riyals" go as a whole.
        $left = HintNumbers::without($term);
        if (self::hasDigit($left)) {
            // The word goes with the signs that touch it: "Khalid (2)", "price-5000", "24/7 Fitness".
            [$word, $between] = ['['.self::OF_WORDS.']*', '[^\s'.self::OF_WORDS.']*'];
            $left = HintNumbers::without((string) preg_replace("~{$between}{$word}[".self::OF_NUMBERS."]{$word}{$between}~u", ' ', $left));
        }
        $hadNumber = $left !== $term;
        $left = HintWords::without($left);
        if ($left === $term) {
            return $term;
        }
        $left = (string) preg_replace('/[()"“”«»]+/u', ' ', $left);
        $left = (string) preg_replace('/^[^\p{L}]+|[^\p{L}\p{M}]+$/u', '', $left);

        return $hadNumber && ! self::hasName($left) ? '' : $left;
    }

    /**
     * Whether a word is left beside a number that can be a name and is not a part of the number. Only beside one: سمية and متين
     * are names of people, though the reader takes them for hundreds in a longer number.
     */
    private static function hasName(string $text): bool
    {
        preg_match_all('/['.self::OF_WORDS.']+/u', UrduText::fold($text), $words);

        return array_any($words[0], static fn (string $word): bool => HintWords::isName($word) && ! HintNumbers::isWord($word));
    }

    /**
     * @param  list<string>  $terms
     * @return list<string>
     */
    public static function forProvider(array $terms, ProviderCapabilities $caps, bool $realtime): array
    {
        $maxCount = $realtime ? $caps->maxRealtimeKeyterms : $caps->maxKeyterms;
        $maxChars = $realtime ? $caps->maxRealtimeKeytermChars : $caps->maxKeytermChars;

        $filtered = array_filter(self::toSend($terms), function (string $t) use ($maxChars, $caps): bool {
            return mb_strlen($t) <= $maxChars && count(explode(' ', $t)) <= $caps->maxKeytermWords;
        });

        return array_slice(array_values($filtered), 0, max(0, $maxCount));
    }

    /** Validation message for one admin-entered term, or null when valid. */
    public static function validate(string $term): ?string
    {
        $clean = self::sanitize([$term])[0] ?? '';
        if ($clean === '') {
            return 'Keyterm cannot be empty.';
        }
        if (mb_strlen($clean) > self::MAX_CHARS) {
            return 'Keep keyterms to '.self::MAX_CHARS.' characters or fewer.';
        }
        if (count(explode(' ', $clean)) > self::MAX_WORDS) {
            return 'Keep keyterms to '.self::MAX_WORDS.' words or fewer.';
        }

        return null;
    }
}

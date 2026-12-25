<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Support\UrduText;

/**
 * Whether a name written in one alphabet is the name written in another: "Khalid" is "خالد" and never "خالدة". Letter by
 * letter, as names differ in little: the same consonants in the same order, a long vowel only where the other has a vowel
 * of its kind, and no pair that `never_the_same` of names.json keeps apart ("Salem سالم" and "Saleem سليم"). SoundCheck,
 * which compares what was heard, forgives a third of the letters, and that is another person here. When in doubt: no.
 */
final class SameName
{
    /** The consonants of Arabic and Urdu, each with its sound here. */
    private const LETTERS = [
        'ب' => 'b', 'پ' => 'p', 'ت' => 't', 'ٹ' => 't', 'ط' => 't', 'ث' => 'T', 'س' => 's', 'ص' => 's', 'ج' => 'j', 'چ' => 'C', 'خ' => 'x',
        'د' => 'd', 'ڈ' => 'd', 'ذ' => 'z', 'ز' => 'z', 'ض' => 'Z', 'ظ' => 'z', 'ژ' => 'j', 'ر' => 'r', 'ڑ' => 'r', 'ش' => 'S', 'غ' => 'G',
        'ف' => 'f', 'ڤ' => 'v', 'ق' => 'q', 'ک' => 'k', 'ك' => 'k', 'گ' => 'g', 'ل' => 'l', 'م' => 'm', 'ن' => 'n', 'ں' => 'n',
    ];

    /** Their vowels: a, i, o are long ones, "A" is the "a" that ends "ليلى", "?" may be any vowel or none, "." is an h. */
    private const VOWELS = [
        'ا' => 'a', 'آ' => 'a', 'و' => 'o', 'ي' => 'i', 'ی' => 'i', 'ے' => 'i', 'ى' => 'A', 'أ' => '?', 'إ' => '?', 'ؤ' => '?', 'ئ' => '?', 'ع' => '?',
        'ح' => '.', 'ه' => '.', 'ہ' => '.', 'ھ' => '.', 'ة' => '.', 'ۃ' => '.',
    ];

    /** What the Latin letters may stand for, the longer ones first. */
    private const LATIN = [
        'tch' => 'C', 'kh' => 'xk', 'gh' => 'Gg', 'sh' => 'S', 'ch' => 'CkSx', 'th' => 'TtzdZ', 'ph' => 'f', 'dh' => 'zdZ', 'zh' => 'jz', 'ck' => 'kq',
        'b' => 'b', 'p' => 'pb', 't' => 't', 's' => 'szT', 'c' => 'kqs', 'k' => 'kqx', 'q' => 'qkg', 'g' => 'gjGkq', 'j' => 'jz', 'z' => 'zZs', 'd' => 'dZz',
        'f' => 'f', 'v' => 'fvb', 'r' => 'r', 'l' => 'l', 'm' => 'm', 'n' => 'n',
    ];

    /** Whether [$latin], in Latin letters, and [$arabic], in Arabic or Urdu ones, are one name. */
    public static function is(string $latin, string $arabic): bool
    {
        if (preg_match('/\p{Arabic}/u', $latin) === 1 || preg_match('/\p{Latin}/u', $arabic) === 1 || self::keptApart($latin, $arabic)) {
            return false;
        }
        // "the" is written onto the Arabic word and may be missing in the other: "Mansoori" is "المنصوري".
        $bare = [preg_replace('/\b(?:al|el|ul)[\s-]+/iu', '', $latin), preg_replace('/(?<!\p{L})ال(?=\p{L}{3})/u', '', $arabic)];
        // "Abdul Rahman", "Abdurrahman" and "عبدالرحمن".
        $servant = [preg_replace('/\babd[\s-]*[uea]?[lr]?[\s-]*(?=\p{L}{2})/iu', 'abd', $latin), preg_replace('/عبد\s*ال(?=\p{L}{2})/u', 'عبد', $arabic)];
        foreach ([[$latin, $arabic], $bare, $servant] as [$one, $other]) {
            $sounds = self::sounds((string) $other);
            // Urdu writes the v of "David" as the o it has no other letter for.
            if (self::match(self::sounds((string) $one), $sounds) || self::match(self::sounds((string) $one, vIsVowel: true), $sounds)) {
                return true;
            }
        }

        return false;
    }

    /** Whether one row of `never_the_same` has a word of [$one] in one of its names and a word of [$other] only in another. */
    public static function keptApart(string $one, string $other): bool
    {
        /** @var list<array<string, list<int>>>|null $rows each row: its spellings, with the numbers of the names they belong to */
        static $rows = null;
        $rows ??= array_map(static function (array $names): array {
            $row = [];
            foreach ($names as $n => $spellings) {
                foreach (self::words($spellings) as $word) {
                    $row[$word][] = $n; // "سلام" is Salam and Sallam
                }
            }

            return $row;
        }, (array) json_decode((string) file_get_contents(resource_path('madad/data/names.json')), true, 512, JSON_THROW_ON_ERROR)['never_the_same']);
        [$ones, $others] = [array_flip(self::words($one)), array_flip(self::words($other))];
        foreach ($rows as $row) {
            [$here, $there] = [array_intersect_key($row, $ones), array_intersect_key($row, $others)];
            if ($here !== [] && $there !== [] && array_intersect(array_merge(...array_values($here)), array_merge(...array_values($there))) === []) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return array_values(array_filter(preg_split('/[^\p{L}\p{M}]+/u', UrduText::fold(mb_strtolower($text))) ?: []));
    }

    /**
     * [$name] as its consonants, each with the vowels behind it. The first has none: it is how the name begins.
     *
     * @return non-empty-list<array{0: string, 1: string}>
     */
    private static function sounds(string $name, bool $vIsVowel = false): array
    {
        $sounds = [['', '']];
        $consonant = static function (string $letters) use (&$sounds): void {
            // Doubled is once: "Hassan" is "حسن".
            if ($sounds[count($sounds) - 1] !== [$letters, '']) {
                $sounds[] = [$letters, ''];
            }
        };
        $rest = str_replace(["\u{06CC}\u{0670}", "\u{0649}\u{0670}", 'تش'], ['ى', 'ى', 'چ'], mb_strtolower($name));
        while ($rest !== '') {
            $letter = mb_substr($rest, 0, 1);
            $long = 1;
            if (isset(self::LETTERS[$letter])) {
                $consonant(self::LETTERS[$letter]);
            } elseif ($letter === 'x') {
                $consonant('kq');
                $consonant('sz');
            } elseif (isset(self::VOWELS[$letter]) || ($letter === 'v' && $vIsVowel) || str_contains('aeiouywh', $letter)) {
                $sounds[count($sounds) - 1][1] .= self::VOWELS[$letter] ?? ['v' => 'w', 'h' => '.'][$letter] ?? $letter;
            } else {
                foreach ([3, 2, 1] as $n) {
                    if (isset(self::LATIN[mb_substr($rest, 0, $n)])) {
                        $consonant(self::LATIN[mb_substr($rest, 0, $n)]);
                        $long = $n;
                        break;
                    }
                }
            }
            $rest = mb_substr($rest, $long);
        }

        return $sounds;
    }

    /**
     * @param  non-empty-list<array{0: string, 1: string}>  $latin
     * @param  non-empty-list<array{0: string, 1: string}>  $arabic
     */
    private static function match(array $latin, array $arabic): bool
    {
        if (count($latin) !== count($arabic) || count($latin) === 1 || ! self::begin($latin[0][1], $arabic[0][1])) {
            return false;
        }
        foreach (array_slice($latin, 1) as $n => [$letters, $vowels]) {
            [$letter, $written] = $arabic[$n + 1];
            $next = $latin[$n + 2] ?? null;
            if (! str_contains($letters, $letter) || ! self::vowels($vowels, $written, $next === null, ($next[1] ?? '') !== '')) {
                return false;
            }
        }

        return true;
    }

    /** Both begin with an h, both with a vowel, or both with their first consonant. */
    private static function begin(string $latin, string $written): bool
    {
        if (str_starts_with($latin, '.') !== str_starts_with($written, '.') || ($latin === '') !== ($written === '')) {
            return false;
        }

        // The "ا" a name begins with may be any vowel; what stands behind it is one of its own: "Omar" and "أويس".
        return self::vowels($latin, (string) preg_replace('/^[a?]/', '?', $written), false, false);
    }

    /**
     * Whether the vowels [$latin] can be the [$written] ones of Arabic letters, which leave the short ones out.
     *
     * @param  bool  $ends  nothing comes behind them
     * @param  bool  $open  a vowel comes behind the next consonant: English says the "a" of "James" and "Blake" as "ay"
     */
    private static function vowels(string $latin, string $written, bool $ends, bool $open): bool
    {
        $has = static fn (string $any): bool => strpbrk($latin, $any) !== false;
        foreach (str_split($written) as $letter) {
            $fits = match ($letter) {
                'a' => $has('a') || ($open && $has('iyou') && strpbrk($written, 'i?') !== false),
                'A' => $ends ? $has('a') : $has('iey'),
                'o' => $has('ouw'),
                'i' => $has('iey') || ($open && $latin === 'a'),
                default => true,
            };
            if (! $fits) {
                return false;
            }
        }
        if ($ends && ($latin === '' ? ! in_array($written, ['', '?'], true) : $written === '' && ! in_array($latin, ['e', '.'], true))) {
            return false;
        }

        // Two vowels together are a long one, and that is always written.
        return preg_match('/aa|ee|oo|ii|uu|ai|ay|ei|ey|ie|ou|au|aw/', $latin) !== 1 || trim($written, '.') !== '';
    }
}

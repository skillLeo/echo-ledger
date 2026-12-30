<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Hindi letters (Devanagari) written in Urdu letters, sound by sound: "आप कैसे हैं" → "آپ کیسے ہیں". An engine that takes
 * Urdu for Hindi writes Urdu speech in Hindi letters, which a reader of Urdu cannot read. The table is the one of the live
 * captions (desktop/src/lib/devanagari.ts, core/Devanagari.kt on the phone, services/madad-ear/src/heard.rs; a test compares
 * them), with the rare signs those leave standing. Hindi spelling is not Urdu spelling ("ज़रूर" → "زرور"): what comes out is
 * readable, never certain, so whoever keeps it marks it as unsure (TranscriptStore).
 */
final class HindiLetters
{
    /** Every sign of the Hindi script: letters, vowel signs, digits, full stops, and the two blocks of old signs. */
    private const ANY = '/[\x{0900}-\x{097F}\x{1CD0}-\x{1CFF}\x{A8E0}-\x{A8FF}]/u';

    /** A letter or a sign on one: what makes a word (not a digit, not a full stop). */
    private const LETTER = '[\x{0900}-\x{0963}\x{0971}-\x{097F}]';

    /** The dot under a letter that makes it another one ("ज" → "ज़"). */
    private const DOT = "\u{093C}";

    /**
     * Numbers, money, days and "not" that lose their meaning letter by letter: a thousand would be "ہجار", zero "سفر", a journey, and
     * July "جلائی", burnt. As Urdu spells them, so every check of a number or a day knows them. Without the dots, which many
     * engines leave out ("हजार" for "हज़ार").
     */
    private const WORDS = [
        'न' => 'نہ', 'बगैर' => 'بغیر',
        'सिफर' => 'صفر', 'जीरो' => 'زیرو', 'एक' => 'ایک', 'पाँच' => 'پانچ', 'छह' => 'چھ', 'छः' => 'چھ', 'उन्यासी' => 'اناسی', 'नब्बे' => 'نوے',
        'निन्यानवे' => 'ننانوے', 'डेढ' => 'ڈیڑھ', 'साढे' => 'ساڑھے', 'हजार' => 'ہزار', 'हजारों' => 'ہزاروں', 'करोड' => 'کروڑ', 'करोडों' => 'کروڑوں',
        'रुपए' => 'روپے', 'रुपये' => 'روپے', 'रूपए' => 'روپے', 'रूपये' => 'روپے', 'रुपया' => 'روپیہ', 'रूपया' => 'روپیہ', 'रुपयों' => 'روپوں',
        'डॉलर' => 'ڈالر', 'डॉलर्स' => 'ڈالرز', 'फीसद' => 'فیصد', 'फीसदी' => 'فیصد', 'अदद' => 'عدد',
        'सुबह' => 'صبح', 'तारीख' => 'تاریخ', 'हफ्ता' => 'ہفتہ', 'हफ्ते' => 'ہفتے', 'हफ्तों' => 'ہفتوں', 'जुमा' => 'جمعہ', 'जुम्मा' => 'جمعہ',
        'जुमे' => 'جمعے', 'जुम्मे' => 'جمعے', 'जुमेरात' => 'جمعرات', 'फरवरी' => 'فروری', 'जुलाई' => 'جولائی',
        'रोजाना' => 'روزانہ', 'माहाना' => 'ماہانہ', 'सालाना' => 'سالانہ',
    ];

    /** A letter and its breathed partner: "अच्छा" is one "چھ", as a letter that is written twice is one. */
    private const BREATHED = ['क' => 'ख', 'ग' => 'घ', 'च' => 'छ', 'ज' => 'झ', 'ट' => 'ठ', 'ड' => 'ढ', 'त' => 'थ', 'द' => 'ध', 'प' => 'फ', 'ब' => 'भ'];

    private const LETTERS = [
        'क' => 'ک', 'ख' => 'کھ', 'ग' => 'گ', 'घ' => 'گھ', 'ङ' => 'ن', 'च' => 'چ', 'छ' => 'چھ', 'ज' => 'ج', 'झ' => 'جھ', 'ञ' => 'ن',
        'ट' => 'ٹ', 'ठ' => 'ٹھ', 'ड' => 'ڈ', 'ढ' => 'ڈھ', 'ण' => 'ن', 'त' => 'ت', 'थ' => 'تھ', 'द' => 'د', 'ध' => 'دھ', 'न' => 'ن',
        'प' => 'پ', 'फ' => 'پھ', 'ब' => 'ب', 'भ' => 'بھ', 'म' => 'م', 'य' => 'ی', 'र' => 'ر', 'ल' => 'ل', 'ळ' => 'ل', 'व' => 'و',
        'श' => 'ش', 'ष' => 'ش', 'स' => 'س', 'ह' => 'ہ',
        // One sign for a letter with its dot; as two signs it is in DOTTED.
        "\u{0929}" => 'ن', "\u{0931}" => 'ر', "\u{0934}" => 'ل', "\u{0958}" => 'ق', "\u{0959}" => 'خ', "\u{095A}" => 'غ', "\u{095B}" => 'ز',
        "\u{095C}" => 'ڑ', "\u{095D}" => 'ڑھ', "\u{095E}" => 'ف', "\u{095F}" => 'ی',
        // Letters of Sindhi, Marwari and Avestan.
        "\u{0978}" => 'ڈ', "\u{0979}" => 'ژ', "\u{097A}" => 'ی', "\u{097B}" => 'گ', "\u{097C}" => 'ج', "\u{097D}" => '', "\u{097E}" => 'ڈ', "\u{097F}" => 'ب',
    ];

    private const DOTTED = ['क' => 'ق', 'ख' => 'خ', 'ग' => 'غ', 'ज' => 'ز', 'ड' => 'ڑ', 'ढ' => 'ڑھ', 'फ' => 'ف', 'य' => 'ی', 'न' => 'ن', 'र' => 'ر', 'ळ' => 'ل'];

    /** A vowel with a letter of its own: at the start of a word, and after another letter. */
    private const VOWELS = [
        'अ' => ['ا', 'ا'], 'आ' => ['آ', 'آ'], 'इ' => ['ا', 'ئ'], 'ई' => ['ای', 'ئی'], 'उ' => ['ا', 'ؤ'], 'ऊ' => ['او', 'ؤ'],
        'ए' => ['اے', 'ئے'], 'ऐ' => ['اے', 'ئے'], 'ओ' => ['او', 'ؤ'], 'औ' => ['او', 'ؤ'], 'ऑ' => ['آ', 'آ'], 'ऋ' => ['ر', 'ر'],
        "\u{0904}" => ['ا', 'ا'], "\u{090D}" => ['اے', 'ئے'], "\u{090E}" => ['اے', 'ئے'], "\u{0912}" => ['آ', 'آ'], "\u{0972}" => ['ا', 'ا'],
        "\u{0960}" => ['ر', 'ر'], "\u{090C}" => ['ل', 'ل'], "\u{0961}" => ['ل', 'ل'], "\u{0950}" => ['اوم', 'اوم'],
        "\u{0973}" => ['ا', 'ا'], "\u{0974}" => ['ا', 'ا'], "\u{0975}" => ['او', 'ؤ'], "\u{0976}" => ['ا', 'ؤ'], "\u{0977}" => ['ا', 'ؤ'],
    ];

    /** A sign on a letter: inside a word, and at its end. Short vowels are not written in Urdu, nor is any sign that is not here. */
    private const SIGNS = [
        "\u{093E}" => ['ا', 'ا'], "\u{0940}" => ['ی', 'ی'], "\u{0942}" => ['و', 'و'], "\u{0949}" => ['و', 'و'], "\u{094A}" => ['و', 'و'],
        "\u{094B}" => ['و', 'و'], "\u{094C}" => ['و', 'و'], "\u{094F}" => ['و', 'و'], "\u{093B}" => ['ا', 'ا'],
        "\u{0945}" => ['ی', 'ے'], "\u{0946}" => ['ی', 'ے'], "\u{0947}" => ['ی', 'ے'], "\u{0948}" => ['ی', 'ے'], "\u{094E}" => ['ی', 'ے'], "\u{0955}" => ['ی', 'ے'],
        "\u{0943}" => ['ر', 'ر'], "\u{0944}" => ['ر', 'ر'], "\u{0962}" => ['ل', 'ل'], "\u{0963}" => ['ل', 'ل'],
        "\u{0902}" => ['ن', 'ں'], "\u{0901}" => ['ں', 'ں'], "\u{0900}" => ['ں', 'ں'], "\u{0903}" => ['ہ', 'ہ'],
        "\u{0964}" => ['۔', '۔'], "\u{0965}" => ['۔', '۔'], "\u{0970}" => ['.', '.'],
    ];

    /** Whether [$text] has any sign of the Hindi script. */
    public static function has(string $text): bool
    {
        return preg_match(self::ANY, $text) === 1;
    }

    /** Whether more of [$text] is Hindi than its full stop, which says nothing about the word before it. */
    public static function inWords(string $text): bool
    {
        return self::has(str_replace(['।', '॥'], '', $text));
    }

    /** [$text] with every Hindi letter in Urdu letters and Hindi digits as 0-9; everything else in it stays byte for byte. */
    public static function inUrdu(string $text): string
    {
        if (! self::has($text)) {
            return $text;
        }
        $chars = mb_str_split(self::prepared($text));
        $letter = static fn (?string $char): bool => $char !== null && preg_match('/^'.self::LETTER.'/u', $char) === 1;
        $out = '';
        for ($at = 0, $count = count($chars); $at < $count; $at++) {
            $char = $chars[$at];
            $starts = ! $letter($chars[$at - 1] ?? null);
            $dotted = ($chars[$at + 1] ?? null) === self::DOT;
            $ends = ! $letter($chars[$at + ($dotted ? 2 : 1)] ?? null);
            if ($dotted && isset(self::DOTTED[$char])) {
                $out .= self::DOTTED[$char];
                $at++;
            } elseif (isset(self::LETTERS[$char])) {
                $out .= self::LETTERS[$char];
            } elseif (isset(self::VOWELS[$char])) {
                $out .= self::VOWELS[$char][$starts ? 0 : 1];
            } elseif (isset(self::SIGNS[$char])) {
                $out .= self::SIGNS[$char][$ends ? 1 : 0];
            } elseif (! self::has($char)) {
                $out .= $char;
            } elseif (($digit = mb_ord($char) - 0x0966) >= 0 && $digit <= 9) {
                $out .= $digit;
            }
        }

        return $out;
    }

    /**
     * What the letters alone cannot say: a few whole words and God's name as they are written, no joiner behind a sign, the "m"
     * in "नवंबर", and a doubled letter once, as Urdu writes it. "सत्तर" is "ستر" (70), and "ستتر" would be 77.
     */
    private static function prepared(string $text): string
    {
        $text = preg_replace(['/(?<=[\x{0900}-\x{097F}])[\x{200C}\x{200D}]+/u', '/\x{0902}(?=[पफबभम])/u'], ['', "म\u{094D}"], $text) ?? $text;
        $text = preg_replace_callback('/'.self::LETTER.'+/u', static fn (array $found): string => self::WORDS[
            str_replace(self::DOT, '', (string) \Normalizer::normalize($found[0], \Normalizer::FORM_D))] ?? $found[0], str_replace('अल्लाह', 'اللہ', $text)) ?? $text;
        $consonant = '([\x{0915}-\x{0939}\x{0958}-\x{095F}]\x{093C}?)';

        return preg_replace_callback("/{$consonant}\\x{094D}(?={$consonant})/u",
            static fn (array $found): string => $found[1] === $found[2] || (self::BREATHED[$found[1]] ?? null) === $found[2] ? '' : $found[0], $text) ?? $text;
    }
}

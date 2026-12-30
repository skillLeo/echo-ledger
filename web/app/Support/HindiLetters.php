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
        'सतहत्तर' => 'ستتر', 'सत्तहत्तर' => 'ستتر', 'सतहतर' => 'ستتر', 'सत्हत्तर' => 'ستتر', 'सथत्तर' => 'ستتر', 'पंचानवे' => 'پچانوے',
        'निन्यानवे' => 'ننانوے', 'निन्यान्वे' => 'ننانوے', 'निन्याणवे' => 'ننانوے', 'नन्यानवे' => 'ننانوے', 'डेढ' => 'ڈیڑھ', 'साढे' => 'ساڑھے', 'हजार' => 'ہزار', 'हजारों' => 'ہزاروں', 'करोड' => 'کروڑ', 'करोडों' => 'کروڑوں',
        'रुपए' => 'روپے', 'रुपये' => 'روپے', 'रूपए' => 'روپے', 'रूपये' => 'روپے', 'रुपया' => 'روپیہ', 'रूपया' => 'روپیہ', 'रुपयों' => 'روپوں',
        'डॉलर' => 'ڈالر', 'डॉलर्स' => 'ڈالرز', 'फीसद' => 'فیصد', 'फीसदी' => 'فیصد', 'अदद' => 'عدد',
        'सुबह' => 'صبح', 'तारीख' => 'تاریخ', 'हफ्ता' => 'ہفتہ', 'हफ्ते' => 'ہفتے', 'हफ्तों' => 'ہفتوں', 'जुमा' => 'جمعہ', 'जुम्मा' => 'جمعہ',
        'जुमे' => 'جمعے', 'जुम्मे' => 'جمعے', 'जुमेरात' => 'جمعرات', 'फरवरी' => 'فروری', 'जुलाई' => 'جولائی',
        'रोजाना' => 'روزانہ', 'माहाना' => 'ماہانہ', 'सालाना' => 'سالانہ',
        "\u{0903}" => ':', // on no letter it is a colon: "6ः30"
    ];

    /**
     * Spellings that stand for more than one word, told apart by the words beside them ([oneOf]): "नो" is "no", "know" or nine, "सो"
     * a hundred, "so" or asleep, "रु" and "रू" are short for rupees or a face. In doubt "نو" and "سو" stay, which Urdu reads as any of these.
     */
    private const SEVERAL = ['नो', 'सो', 'रु', 'रू'];

    /** How the words beside such a one decide it. */
    private const BY_A_WORD = 'word';

    private const BY_A_NUMBER = 'number';

    private const NOT_DECIDED = 'not';

    /** They tell a day or a place in a row and count nothing: "आज नो मीटिंग" is "no meeting today". */
    private const NO_COUNT = 'آج|پرسوں|صبح|دوپہر|شام|سویرے|جمعرات|جمعہ|جمعے|ہفتہ|اتوار|سوموار|منڈے|ٹیوزڈے|سنیچر|سینچر|پہلا|پہلی|دوسرا|دوسری|دوسرے|تیسرا|تیسری|تیسرے'
        .'|چوتھا|چوتھی|چوتھے|today|tomorrow|yesterday|tonight|morning|afternoon|evening|first|third';

    /** What is counted stands behind its number; before another word it has a number of its own: "पाँच हज़ार रुपये नो". */
    private const MEASURES = 'روپے|روپیہ|روپیے|روپیا|پیسے|پیسہ|ڈالر|ڈالرز|پاؤنڈ|یورو|ریال|درہم|دینار|فیصد|پرسنٹ|پرسینٹ|کلو|کلوگرام|گرام|میٹر|لیٹر|سیکنڈ|منٹ|منٹس'
        .'|گھنٹہ|گھنٹے|گھنٹوں|دن|دنوں|ہفتے|ہفتوں|ماہ|مہینہ|مہینے|مہینوں|سال|سالوں|تاریخ|بجے|جنوری|فروری|مارچ|اپریل|مئی|جون|جولائی|اگست|ستمبر|اکتوبر|نومبر|دسمبر'
        .'|rupees?|dollars?|dirhams?|riyals?|percent|seconds?|minutes?|hours?|days?|weeks?|months?|years?';

    /** Before these "नो" is the "no", also behind a number: "पाँच सो नो प्रॉब्लम". */
    private const NO_BEFORE = 'प्रॉब्लम|प्रोब्लम|इश्यू|इशू|नीड|चांस|डाउट';

    /** Behind these it is "know". In Urdu letters, as the next two lists: the words beside it may have come in either script. */
    private const KNOW_BEHIND = ['آئی', 'یو', 'وی', 'دے', 'می', 'ڈونٹ', 'ٹو'];

    /** Before these it is nine, as it is beside a number or a time. */
    private const O_CLOCK = ['بج', 'بجکر', 'بجنے'];

    /** Before the first and behind the others it may be nine: the last of the first are things that are counted, one or many. */
    private const NINE_BEFORE = ['سے', 'تک', 'کے', 'کا', 'کی', 'کو', 'میں', 'پر', 'ہی', 'نمبر', 'والا', 'والے', 'والی',
        'لوگ', 'لوگوں', 'بندے', 'بندوں', 'آدمی', 'بار', 'پوئنٹ', 'پوائنٹ', 'ڈبل', 'ٹرپل',
        'پیج', 'پیجیج', 'پیجیس', 'پیجز', 'پنے', 'سفے', 'سپھے', 'صفحے', 'صفحہ', 'صفحات', 'پیس', 'پیسیج',
        'سکرین', 'سکرینس', 'سکرینیں', 'سکرینز', 'اسکرین', 'اسکرینز', 'اسکرینیں', 'آئٹم', 'آئٹمس', 'آئٹمز',
        'یوزر', 'یوجر', 'یوزرس', 'یوجرس', 'یوزرز', 'بچے', 'بچوں', 'بچا', 'بچہ'];

    private const NINE_BEHIND = ['کے', 'نمبر', 'سیکٹر', 'بلوک', 'بلاک', 'پھیج', 'فیز', 'پھلور', 'فلور', 'کلاس', 'روم', 'گیٹ', 'پیج', 'ڈبل', 'ٹرپل'];

    /** Before these "सो" is the English "so"; "आई" alone is Urdu, "came". */
    private const SO_BEFORE = 'मच|मेनी|फार|ऑन|गुड|नाइस|सॉरी|सोरी|गाइज|यू|वी|इट|इट्स|दिस|दैट|दैट्स|देयर|द|इफ|व्हाट|वॉट|व्हेन|व्हाई|हाउ|लेट्स|ओके|यस|प्लीज|बेसिकली|एक्चुअली'
        .'|आई\s+(?:एम|थिंक|विल|हैव|कैन|वुड|डोंट|जस्ट|मीन|गेस|सेड|नीड|वांट)|नो\s+(?:'.self::NO_BEFORE.')';

    /** And behind these, at the end: "आई थिंक सो।" */
    private const SO_BEHIND = ['تھنک', 'ہوپ', 'گیس'];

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
        return self::has($text) ? self::written(self::prepared($text, false)) : $text;
    }

    /**
     * As [inUrdu], for a text that has no list of its words: one of SEVERAL that the words beside it do not decide says itself
     * that it is not sure, "[?word]" (UnsureMarkers). Without those signs it is what [inUrdu] writes.
     */
    public static function inUrduMarked(string $text): string
    {
        return self::has($text) ? self::written(self::prepared($text, true)) : $text;
    }

    /** [$text], prepared, letter by letter. */
    private static function written(string $text): string
    {
        $chars = mb_str_split($text);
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
     * in "नवंबर", 91 to 99 with "नवे" at the end, which many write "नबे", and a doubled letter once, as Urdu writes it. "सत्तर" is
     * "ستر" (70), and "ستتر" would be 77. [$marked]: with a sign on each of SEVERAL that is not decided.
     */
    private static function prepared(string $text, bool $marked): string
    {
        $text = preg_replace(['/(?<=[\x{0900}-\x{097F}])[\x{200C}\x{200D}]+/u', '/\x{0902}(?=[पफबभम])/u', '/(?<=ान)[बव]े\x{0902}?(?!'.self::LETTER.')/u'], ['', "म\u{094D}", 'वे'], $text) ?? $text;
        // The runs of letters stand at the odd places, what is between them at the even ones.
        $parts = preg_split('/('.self::LETTER.'+)/u', str_replace('अल्लाह', 'اللہ', $text), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $beside = static fn (array $parts, int $at): array => [implode('', array_slice($parts, max(0, $at - 4), min(4, $at))), implode('', array_slice($parts, $at + 1, 4))];
        $how = [];
        for ($at = 1, $count = count($parts); $at < $count; $at += 2) {
            $word = self::withoutDots($parts[$at]);
            if (in_array($word, self::SEVERAL, true)) {
                [$written, $how[$at]] = self::oneOf($word, ...$beside($parts, $at));
            } else {
                $written = self::WORDS[$word] ?? null;
            }
            $parts[$at] = $written ?? $parts[$at];
        }
        if ($marked) {
            // A day beside it, or a price before it, is no number that decides it.
            $how = array_combine(array_keys($how), array_map(static fn (string $by, int $at): string => $by === self::BY_A_NUMBER
                && ! self::isCounted(...[...$beside($parts, $at), true]) ? self::NOT_DECIDED : $by, $how, array_keys($how)));
            // Such a word decides no other one until a number decides it: "सो नो" is "so, no" or 109. Once from the left and once from the right.
            $counted = array_keys($how, self::BY_A_NUMBER, true);
            $isMoney = static fn (int $at): bool => $parts[$at] === 'روپے' && $how[$at] !== self::NOT_DECIDED;
            $known = array_replace($parts, array_fill_keys(array_filter(array_keys($how), static fn (int $at): bool => ! $isMoney($at)), '?'));
            foreach ([...$counted, ...array_reverse($counted)] as $at) {
                if (self::isCounted(...[...$beside($known, $at), true])) {
                    $known[$at] = $parts[$at];
                }
            }
            foreach (array_keys($how) as $at) {
                if ($known[$at] === '?' && $how[$at] !== self::BY_A_WORD) {
                    $parts[$at] = "[?{$parts[$at]}]";
                }
            }
        }
        $text = implode('', $parts);
        $consonant = '([\x{0915}-\x{0939}\x{0958}-\x{095F}]\x{093C}?)';

        return preg_replace_callback("/{$consonant}\\x{094D}(?={$consonant})/u",
            static fn (array $found): string => $found[1] === $found[2] || (self::BREATHED[$found[1]] ?? null) === $found[2] ? '' : $found[0], $text) ?? $text;
    }

    /**
     * What [$word], one of SEVERAL, is between [$before] and [$behind], and how they decide it. Null where its own letters say
     * it, or nobody can know.
     *
     * @return array{0: string|null, 1: self::BY_A_WORD|self::BY_A_NUMBER|self::NOT_DECIDED}
     */
    private static function oneOf(string $word, string $before, string $behind): array
    {
        [$before, $behind] = [self::withoutDots($before), self::withoutDots($behind)];
        // The words right beside it, in Urdu letters: a comma or a full stop parts them.
        preg_match('/([\p{L}\p{M}\p{N}]+)[\s\p{Pd}]+$/u', $before, $last);
        preg_match('/^[\s\p{Pd}]+([\p{L}\p{M}\p{N}]+)/u', $behind, $next);
        [$last, $next] = array_map(self::inUrdu(...), [$last[1] ?? '', $next[1] ?? '']);
        $isCounted = self::isCounted($before, $behind);
        $goesOn = static fn (string $words): bool => preg_match('/^[\s\p{Pd}]+(?:'.$words.')(?!'.self::LETTER.')/u', $behind) === 1;

        return match ($word) {
            'नो' => match (true) {
                $goesOn(self::NO_BEFORE) => ['no', self::BY_A_WORD],
                $isCounted => [null, in_array($next, self::O_CLOCK, true) ? self::BY_A_WORD : self::BY_A_NUMBER],
                in_array($last, self::KNOW_BEHIND, true) => ['know', self::BY_A_WORD],
                in_array($next, self::O_CLOCK, true) => [null, self::BY_A_WORD],
                // "मैं" is "I" and "में" is "in", which Urdu writes alike: "no, I …".
                (in_array($next, self::NINE_BEFORE, true) && ! $goesOn('मैं')) || in_array($last, self::NINE_BEHIND, true) => [null, self::NOT_DECIDED],
                default => ['no', self::NOT_DECIDED],
            },
            'सो' => match (true) {
                ! self::isCounted($before, '') && ($goesOn(self::SO_BEFORE) || ($next === '' && in_array($last, self::SO_BEHIND, true))) => ['so', self::BY_A_WORD],
                default => [null, $isCounted ? self::BY_A_NUMBER : self::NOT_DECIDED],
            },
            default => match (true) {
                $last === 'ب' || $next === 'ب' => ['رو', self::BY_A_WORD], // "रू-ब-रू", face to face
                preg_match('/^[.॰]/u', $behind) === 1 => ['روپے', self::BY_A_WORD],
                $isCounted => ['روپے', self::BY_A_NUMBER],
                default => [$word === 'रु' ? 'روپے' : null, self::NOT_DECIDED],
            },
        };
    }

    /** Whether a number stands right before or behind a word; in "आठ या नो" it stands one further. [$sure]: one that can be nothing else. */
    private static function isCounted(string $before, string $behind, bool $sure = false): bool
    {
        preg_match('/([\p{L}\p{M}\p{N}]+)[\s\p{Pd}]+(?:(?:या|और|से|یا|اور|سے)\s+)?$/u', $before, $last);
        preg_match('/^[\s\p{Pd}]+([\p{L}\p{M}\p{N}]+)/u', $behind, $next);

        [$last, $next] = array_map(static fn (string $said): string => self::inUrdu(self::withoutDots($said)), [$last[1] ?? '', $next[1] ?? '']);
        if ($sure) {
            return (NumberWords::sure($last) && preg_match('/^(?:'.self::NO_COUNT.'|'.self::MEASURES.')$/iu', $last) !== 1)
                || (NumberWords::sure($next) && preg_match('/^(?:'.self::NO_COUNT.')$/iu', $next) !== 1);
        }

        return NumberWords::only($last) || NumberWords::only($next);
    }

    /** [$text] without the dots under Hindi letters, which many engines leave out. */
    private static function withoutDots(string $text): string
    {
        return (string) \Normalizer::normalize(str_replace(self::DOT, '', (string) \Normalizer::normalize($text, \Normalizer::FORM_D)), \Normalizer::FORM_C);
    }
}

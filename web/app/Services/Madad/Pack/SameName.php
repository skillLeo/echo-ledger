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

    /** Their vowels: a, i, o are long ones, "A" is the "a" that ends "ليلى", "?" any vowel or none, "." an h, "," one that ends a word or that Urdu writes for a breath. */
    private const VOWELS = [
        'ا' => 'a', 'آ' => 'a', 'و' => 'o', 'ي' => 'i', 'ی' => 'i', 'ے' => 'i', 'ى' => 'A', 'أ' => '?', 'إ' => '?', 'ؤ' => '?', 'ئ' => '?', 'ع' => '?',
        'ح' => '.', 'ه' => '.', 'ہ' => '.', 'ھ' => ',', 'ة' => ',', 'ۃ' => ',',
    ];

    /** What the Latin letters may stand for, the longer ones first. */
    private const LATIN = [
        'tch' => 'C', 'kh' => 'xk', 'gh' => 'Gg', 'sh' => 'S', 'ch' => 'CkSx', 'th' => 'TtzdZ', 'ph' => 'f', 'dh' => 'zdZ', 'zh' => 'zj', 'ck' => 'kq',
        'b' => 'b', 'p' => 'pb', 't' => 't', 's' => 'szT', 'c' => 'kqs', 'k' => 'kqx', 'q' => 'qkg', 'g' => 'gjGkq', 'j' => 'jz', 'z' => 'zZs', 'd' => 'dZz',
        'f' => 'f', 'v' => 'fvb', 'r' => 'r', 'l' => 'l', 'm' => 'm', 'n' => 'n',
    ];

    /** Those of them that may hold an h: "Fathi" is "فتحي", "Azhar" is "أزهر", "Chaudhry" is "چوہدری". */
    private const WITH_H = ['TtzdZ', 'zdZ', 'zj'];

    /**
     * Names with the same consonants that belong to different people, written as `never_the_same` of names.json is: each
     * string is one name in its spellings. Latin letters leave open which vowel is long, so "Omar" could be "عمار".
     */
    private const NEAR = [
        ['Omar Umar Omer Umer عمر', 'Ammar Amar عمار', 'Amir Ameer أمير', 'Aamir Aamer Amer عامر', 'Umair Omair Umayr عمير', 'Amr عمرو', 'Amira Ameera أميرة', 'Amara عمارة'],
        ['Alaa Ala علاء', 'Alia Aliaa Alya علياء', 'Ola علا', 'Eli Elie إيلي', 'Ali Aly علي', 'Ayla Aila آيلا'],
        ['Karim Kareem Kerim كريم', 'Karam كرم', 'Akram أكرم', 'Ikram Ikraam إكرام'],
        ['Rana رنا رانا', 'Rina Reena رينا', 'Rayana Rayyana ريانة'],
        ['Asad Assad أسد', 'Asaad Assaad أسعد', 'Saad سعد', 'Saeed Said سعيد', 'Saud Saoud سعود', 'Suad Souad سعاد', 'Saeeda Saida سعيدة', 'Sada صدى'],
        ['Muaz Moaz Muadh معاذ', 'Moiz Muizz Moeez Muiz معز'],
        ['Nada ندى', 'Nida Nidaa نداء', 'Naeda نائدة'],
        ['Sara Sarah سارة سارا', 'Saira سائرة', 'Samira Sameera سميرة', 'Samara سمارة'],
        ['Hala هالة هلا', 'Hela Heila هيلة', 'Halla حلا'],
        ['Dana Daana دانة دانا', 'Dina Deena دينا', 'Dania Daniya دانية دانيا', 'Diana ديانا', 'Dunya Donia دنيا'],
        ['Lina Leena لينا لينة', 'Lana لانا', 'Layana ليانة'],
        ['Lama لمى', 'Lima ليما', 'Alma ألما', 'Ilma علما'],
        ['Hana Hanaa هناء هنا', 'Hina Heena حنا'],
        ['Amal Amel أمل', 'Amaal آمال'],
        ['Iman Eman Imaan إيمان', 'Ayman Aymen أيمن', 'Yaman يمان', 'Amin Ameen أمين', 'Aman أمان'],
        ['Kamal Kamaal كمال', 'Kamil Kamel كامل', 'Kumail Kumayl كميل'],
        ['Jaber جابر', 'Jabbar جبار', 'Jabr جبر', 'Jubair Jubayr جبير'],
        ['Nabila Nabeela نبيلة', 'Nubla نبلة'],
        ['Adla عدلة', 'Adila Aadila عادلة', 'Adeela عديلة'],
        ['Salman Salmaan سلمان', 'Sulaiman Suleiman Sulayman Soliman سليمان'],
        ['Aslam أسلم', 'Islam Eslam إسلام'],
        ['Zaid Zayd زيد', 'Ziad Ziyad زياد', 'Zayed زايد'],
        ['Fahd Fahad فهد', 'Fahid Fuhaid فهيد'],
        ['Fahim Faheem فهيم', 'Fahham فهام'],
        ['Anas أنس', 'Anis Anees أنيس'],
        ['Hadia Hadiya هادية', 'Hedaya هداية', 'Hadiyya هدية'],
        ['Safa Safaa صفاء صفا', 'Safwa صفوة', 'Safi صافي', 'Saifi سيفي', 'Safiyy صفي'],
        ['Asif آصف', 'Yusuf Yousuf Youssef Yousef يوسف'],
        ['Munira Muneera منيرة', 'Manara منارة', 'Mona Muna منى', 'Mina Meena مينا'],
        ['Nour Noor Nur نور', 'Nawar نوار', 'Noura Nora Nura نورة نورا', 'Naira Nayera نائرة'],
        ['Marwa مروة', 'Mira Meera ميرا'],
        ['Maram مرام', 'Mariam Maryam Miriam مريم'],
        ['Reem Rim ريم', 'Rayyam ريام', 'Ram رام', 'Rama راما', 'Rima Reema ريما'],
        ['Basem Basim Bassem باسم', 'Bassam بسام', 'Basma بسمة', 'Basima Basema باسمة'],
        ['Qasim Qasem Kassem قاسم', 'Qassam قسام', 'Qaseem قسيم'],
        ['Kubra كبرى', 'Kabira كبيرة'],
        ['Samia Samiya سامية', 'Sumaya Sumayya Somaya سمية', 'Sama Samaa سما سماء', 'Samah سماح', 'Sima Seema سيما'],
        ['Usama Osama أسامة', 'Asma Asmaa أسماء'],
        ['Yasir Yaser ياسر', 'Yasar يسار', 'Yaseer يسير', 'Yusra يسرى', 'Yasira ياسرة'],
        ['Arif Aref عارف', 'Areef عريف'],
        ['Latif Lateef لطيف', 'Lutf لطف'],
        ['Sharif Shareef شريف', 'Sharaf شرف'],
        ['Hakim Hakeem حكيم', 'Hakam حكم', 'Hakem حاكم', 'Hakima Hakeema حكيمة', 'Hikma Hikmah حكمة'],
        ['Saleh Salih صالح', 'Salah صلاح', 'Sahla سهلة', 'Saliha Saleha صالحة'],
        ['Jawad Jawwad جواد', 'Joud Jood جود'],
        ['Zahra Zahraa زهراء زهرة', 'Zahira زاهرة ظهيرة', 'Zuhra Zohra زهرة', 'Zara زارا'],
        ['Hamda حمدة', 'Hamida Hameeda حميدة'],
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

    /** Whether one row of `never_the_same` or NEAR has a word of [$one] in one of its names and a word of [$other] only in another. */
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
        }, [...json_decode((string) file_get_contents(dirname(__DIR__, 4).'/resources/madad/data/names.json'), true, 512, JSON_THROW_ON_ERROR)['never_the_same'], ...self::NEAR]);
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
        // The h that ends a word is hardly heard, in "Fatimah Ali" and in "فاطمہ علی"; at the end of a name it may be: "Taha" is "طه".
        $rest = (string) preg_replace(['/(?<=[ae])h(?=[\s-]+\p{L})/u', '/[هہ](?=[\s-]+\p{L})/u', '/[هہ]$/u'], ['', 'ة', 'هة'], $rest);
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
            if (! str_contains($letters, $letter) || ! self::vowels($vowels, $written, $next === null, ($next[1] ?? '') !== '', array_intersect([$letters, $next[0] ?? ''], self::WITH_H) !== [])) {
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
     * @param  bool  $withH  the consonant before or behind them may hold an h
     */
    private static function vowels(string $latin, string $written, bool $ends, bool $open, bool $withH = false): bool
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
        // The "ة" of a woman's name is heard: "Aliya" is "عالية" and "Ali" is not. All of "Rania" is written: "رنا" is Rana, "هادي" not Hadia.
        if ($ends && ((preg_match('/[.,]$/', $written) === 1 && ! $has('a') && ! str_contains('e.', substr($latin, -1)))
            || (preg_match('/[iy]a\.?$/', $latin) === 1 && preg_match('/[i?][aA.,?]+$/', $written) !== 1))) {
            return false;
        }
        // An h before a vowel, or in the middle of the written name, is in both: "Zahid" is not "زيد", "Zaid" not "زاهد", "Saliha" not "صالح".
        $h = str_contains($written, '.');
        if ((preg_match('/\.[aeiouy]/', $latin) === 1 && (! $h || ($ends && str_ends_with($written, '.')))) || ($h && ! $ends && ! $withH && ! $has('.'))) {
            return false;
        }

        // Two vowels together are a long one, and that is always written.
        return preg_match('/aa|ee|oo|ii|uu|ai|ay|ei|ey|ie|ou|au|aw/', $latin) !== 1 || trim($written, '.,') !== '';
    }
}

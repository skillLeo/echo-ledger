<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Finds a correction that would change a number: digits, amounts, percents, dates and times, and the words for them in
 * English, Arabic, Urdu and Urdu in Latin letters. Such a correction is right in the one line where it was made. Kept as a
 * rule ("always write 4,000 as 5,000") it would change what people said in every later recording.
 */
final class NumberWords
{
    /** Words that say a number, an amount, a date or a time wherever they stand. */
    private const SURE = [
        // Numbers.
        'zero one two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen seventeen eighteen nineteen
         twenty thirty forty fourty fifty sixty seventy eighty ninety hundred hundreds thousand thousands lac lacs lakh lakhs crore crores
         million millions billion billions trillion trillions half quarter dozen dozens double triple twice
         first third fourth fifth sixth seventh eighth ninth tenth eleventh twelfth twentieth thirtieth',
        'ایک دو تین چار پانچ چھ چھے چھہ سات آٹھ نو دس گیارہ بارہ تیرہ چودہ پندرہ سولہ سترہ اٹھارہ انیس بیس اکیس بائیس تئیس تیئیس چوبیس پچیس چھبیس
         ستائیس اٹھائیس انتیس تیس اکتیس بتیس تینتیس چونتیس پینتیس چھتیس سینتیس اڑتیس انتالیس چالیس اکتالیس بیالیس تینتالیس چوالیس پینتالیس چھیالیس
         سینتالیس اڑتالیس انچاس پچاس اکیاون باون ترپن چوون پچپن چھپن ستاون اٹھاون انسٹھ ساٹھ اکسٹھ باسٹھ تریسٹھ چونسٹھ پینسٹھ چھیاسٹھ سڑسٹھ اڑسٹھ
         انہتر ستر اکہتر تہتر چوہتر پچہتر چھہتر ستتر اٹھہتر اناسی اسی اکیاسی بیاسی تراسی چوراسی پچاسی چھیاسی ستاسی اٹھاسی نواسی نوے اکیانوے بانوے
         ترانوے چورانوے پچانوے چھیانوے ستانوے اٹھانوے ننانوے سو ہزار ہزاروں لاکھ لاکھوں کروڑ کروڑوں ارب کھرب ملین بلین صفر
         آدھا آدھی آدھے نصف پاؤ چوتھائی تہائی ڈیڑھ ڈھائی ساڑھے پونے پہلا پہلی دوسرا دوسری دوسرے تیسرا تیسری تیسرے چوتھا چوتھی چوتھے چھٹا چھٹی درجن دگنا',
        'واحد واحدة اثنان اثنين اثنتان اثنتين اتنين تنين ثلاث ثلاثة تلات تلاتة أربع أربعة خمس خمسة ست ستة سبع سبعة ثمان ثماني ثمانية تمن تمانية تسع تسعة
         عشر عشرة إحدى عشرون عشرين ثلاثون ثلاثين تلاتين أربعون أربعين خمسون خمسين ستون ستين سبعون سبعين ثمانون ثمانين تمانين تسعون تسعين
         مئة مائة مية ميه مئات مئتان مئتين مائتان مائتين ميتين ثلاثمئة ثلاثمائة أربعمئة أربعمائة خمسمئة خمسمائة ستمئة ستمائة سبعمئة سبعمائة
         ثمانمئة ثمانمائة تسعمئة تسعمائة ألف ألفا ألفان ألفين آلاف مليون مليونان مليونين ملايين مليار مليارات نصف نص ربع ثلث ثلثين ثلثان ضعف دزينة
         أولى ثالث ثالثة رابع رابعة خامس خامسة سادس سادسة سابع سابعة ثامن ثامنة تاسع تاسعة عاشر عاشرة',
        'ek paanch panch chaar chhe gyarah barah terah chaudah pandrah solah satrah atharah unees chalees pachaas pachas hazar hazaar karor
         adha aadha dedh derh dhai sarhe',
        // Amounts and shares.
        'aed dhs dirham dirhams sar riyal riyals rial rials qar kwd bhd omr dinar dinars jod egp pkr inr rs rupee rupees usd dollar dollars
         aud sgd hkd eur euro euros gbp pound pounds chf franc francs cny yuan jpy yen fils halala halalas cents paisa paise pence percent pct
         kg kgs kilo kilos gram grams litre litres liter liters km kilometer kilometers kilometre kilometres meter meters metre metres inch inches',
        'درہم روپے روپیہ روپیے پیسے پیسہ ڈالر پاؤنڈ یورو ریال دینار فیصد کلو کلوگرام گرام میٹر لیٹر',
        'درهم درهما دراهم درهمين ريال ريالا ريالات ريالين دينار دينارا دنانير جنيه جنيها ليرة فلس هللة قرش دولار دولارا دولارات يورو روبية
         فيصد بالمئة بالمائة كيلو كجم غرام جرام متر لتر',
        // Dates and times.
        'january february march april may june july august september october november december
         monday tuesday wednesday thursday friday saturday sunday today tomorrow yesterday tonight noon midnight morning afternoon evening
         hr hrs hour hours min mins minute minutes sec secs second seconds day days week weeks month months year years',
        'جنوری فروری مارچ اپریل مئی جون جولائی اگست ستمبر اکتوبر نومبر دسمبر جمعرات جمعہ ہفتہ اتوار سوموار آج پرسوں صبح دوپہر شام
         سیکنڈ منٹ گھنٹہ گھنٹے گھنٹوں دن دنوں ہفتے ہفتوں ماہ مہینہ مہینے مہینوں سال سالوں تاریخ بجے',
        'يناير فبراير مارس أبريل إبريل مايو يونيو يوليو أغسطس سبتمبر أكتوبر نوفمبر ديسمبر كانون شباط آذار نيسان أيار حزيران تموز أيلول تشرين
         الأحد الاثنين الإثنين الثلاثاء الأربعاء الخميس الجمعة السبت اليوم غدا بكرة أمس صباحا مساء ظهرا
         ثانية ثواني دقيقة دقائق ساعة ساعات ساعتين يوما يومين أيام أسبوع أسبوعين أسابيع شهر شهرا شهرين أشهر شهور سنة سنتين سنوات سنين عام أعوام تاريخ',
        'jumerat itwar',
    ];

    /**
     * Words that are more often something else: a name, a plain word, a letter. They count when both sides have nothing but
     * such words ("am" → "pm", "Sat" → "Sun", the K of "5 K" → M), or beside a sure one ("5 km" → "5 m").
     */
    private const MAYBE = [
        'k m b g h l s t am pm st nd rd th dh sr qr kd bd us re try cad lira cent tn mn mln bn bln cr mg gm gms lb lbs oz ton tons ltr ml cm
         mm mile miles ft feet foot sqft sqm kb mb gb tb hz khz mhz ghz kw kwh mw hp pc pcs piece pieces wk wks mo yr yrs once
         jan feb mar apr jun jul aug sep sept oct nov dec mon tue tues wed thu thur thurs fri sat sun night
         do teen char saat aath nau das dus bees tees saath sattar assi nabbe sau arab sawa paune aaj kal peer mangal budh juma',
        'بہتر چون سوا پہلے پیر منگل بدھ کل روز رات محرم رجب شعبان رمضان شوال',
        'في أول ثاني أحد آب محرم رجب شعبان رمضان شوال ليلا يوم',
    ];

    /** Whether writing [$to] for [$from] changes a number, or is about nothing but one. A number inside a name may stay: "covid 19" → "COVID-19". */
    public static function changedBy(string $from, string $to): bool
    {
        [$old, $new] = [self::read($from), self::read($to)];
        if (($old['sure'] || $new['sure']) && $old['numbers'] !== $new['numbers']) {
            return true;
        }

        return $old['numbers'] !== [] && ! $old['words'] && ! $new['words'];
    }

    /** Whether [$text] is nothing but a number, a date or a time. */
    public static function only(string $text): bool
    {
        $read = self::read($text);

        return $read['numbers'] !== [] && ! $read['words'];
    }

    /** @return array{numbers: list<string>, sure: bool, words: bool} the numbers of [$text] in their order, and whether it has other words */
    private static function read(string $text): array
    {
        $read = ['numbers' => [], 'sure' => false, 'words' => false];
        // 4,000 and 3:30 are one number each; "5pm" is two parts; % and currency signs stand alone.
        $text = (string) preg_replace('/(?<![\p{L}\p{M}])([ap])\.\s?m(?![\p{L}\p{M}])/u', '$1m', UrduText::fold($text));
        preg_match_all('~\p{N}+(?:[.,:/٫٬،-]\p{N}+)*|[\p{L}\p{M}]+|[%٪‰％﹪\p{Sc}]~u', $text, $parts);
        foreach ($parts[0] as $part) {
            $sure = preg_match('/^[\p{L}\p{M}]/u', $part) !== 1 ? true : self::lookUp($part);
            if ($sure === null) {
                $read['words'] = true;

                continue;
            }
            $read['numbers'][] = $part;
            $read['sure'] = $read['sure'] || $sure;
        }

        return $read;
    }

    /** True for a sure number word, false for one that may be something else, null for any other word. */
    private static function lookUp(string $word): ?bool
    {
        /** @var array<string, bool>|null $known */
        static $known = null;
        $known ??= array_fill_keys(self::folded(self::SURE), true) + array_fill_keys(self::folded(self::MAYBE), false);
        if (isset($known[$word])) {
            return $known[$word];
        }
        // Arabic writes "and", "by", "for" and "the" onto the word (وعشرين, بخمسة, الدرهم); Urdu the "th" (پانچواں, دسویں).
        foreach (['/^[وف]?[بلک]?ال(?=..)/u', '/^لل(?=...)/u', '/^[وف]?[بلک]?(?=...)/u', '/(?<=..)و(?:اں|یں)$/u'] as $glued) {
            $bare = (string) preg_replace($glued, '', $word);
            if (isset($known[$bare])) {
                return $known[$bare];
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $lists
     * @return list<string>
     */
    private static function folded(array $lists): array
    {
        return preg_split('/\s+/u', UrduText::fold(implode(' ', $lists)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
